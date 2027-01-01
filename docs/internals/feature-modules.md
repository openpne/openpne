# Feature modules

OpenPNE serves three UI surfaces:

- **Admin** — React + Inertia, an app of its own beside Modern's (see [admin-navigation.md](admin-navigation.md)).
- **Classic** — Blade, OpenPNE 3-compatible surface (see [classic-compatibility.md](classic-compatibility.md)).
- **Modern** — React + Inertia, the long-term product surface.

A feature's business behavior lives **once**, in a shared feature module under
[`app/Features/{Feature}/`](../../app/Features), and each surface is a thin
adapter over it. The same delete, the same visibility rule, and the same side
effect are never re-implemented per surface. The building blocks are:

| Block | Holds | Lives in |
|-------|-------|----------|
| **Action** | a mutation (with its transaction, cleanup, and side effects) | `app/Features/{Feature}/Actions/` |
| **Query** | a read workflow, with visibility constraints baked in | `app/Features/{Feature}/Queries/` |
| **Data** | an explicit input/output shape, when it is shared or non-trivial | `app/Features/{Feature}/Data/` |
| **Serializer** | a stable payload shape for Inertia and a future API | `app/Features/{Feature}/Serializers/` |

A feature also owns its domain exceptions (`Exceptions/`), its events
(`Events/`), and any feature-specific primitive it exposes — e.g.
[`Block/BlockLookup`](../../app/Features/Block/BlockLookup.php),
[`Friend/FriendRequestLock`](../../app/Features/Friend/FriendRequestLock.php). A primitive
shared across features instead lives outside any one feature, e.g.
[`Support/Visibility`](../../app/Support/Visibility.php) (content visibility for diaries and
profiles).

This directory layout is conventional, not enforced (there is no PHP interface a
feature implements, and no architecture test). The **boundaries** below are the
contract; the folders are how we keep them visible.

## Terminology: Serializer, not Resource

A feature's output transformer is a **Serializer**, never a "Resource": to
Laravel that is one way of writing one. A Serializer may internally use a
Laravel `JsonResource`, but the feature folder is `Serializers/`, and in practice
serializers are plain classes with static methods returning explicit array
shapes — see [`FriendSerializer`](../../app/Features/Friend/Serializers/FriendSerializer.php).
A **row of an admin list** (`AdminList::row()`) is the admin's own presentation, not a shared contract.

## Boundary rules

- Mutations go in **Actions**; read workflows go in **Queries**.
- An Action receives a **Data object, typed values, models, or IDs — never an
  `Illuminate\Http\Request` or a `FormRequest`**. The FormRequest stays at the
  adapter boundary and converts HTTP input into a Data object or typed arguments.
- Serialization for Inertia / a future API goes in **Serializers**. Eloquent
  models do not cross the network through `toArray()`; they go through a
  serializer so the exposed columns stay explicit.
- Controllers, Blade views, Inertia pages, and admin screens stay thin.
- A surface may freely vary route, layout, redirect, and visual components. It
  must **not** fork a feature's rules, side effects, or compatibility behavior
  per surface.

[`FeatureModuleBoundaryTest`](../../tests/Feature/Architecture/FeatureModuleBoundaryTest.php) pins four
rules in CI: HTTP stays at the adapter boundary, transactions live in Actions, no feature file
imports another feature's controller, and in a feature only a controller imports a FormRequest.

The intended call flow:

```text
Controller / FormRequest -> Data -> Action / Query -> model changes or payload
```

## What a feature takes

A screen's form and an AI tool are two doors to the same feature. Where it would be a fault that only one of them changed,
it is written once, in the feature: the fields, their limits, what they must satisfy together, and how a change of a part is put over the
whole (such as [`CalendarEntryInput`](../../app/Features/GroupCalendar/CalendarEntryInput.php) and
[`EventInput`](../../app/Features/GroupEvent/EventInput.php); a body alone, [`TimelineBody`](../../app/Features/Timeline/TimelineBody.php)).
The FormRequest and the tool read it there, and neither reads the other.

What differs by who is asking stays at the door: the names of the arguments and their descriptions, what may be left out, how a refusal is told,
what is answered, and what an AI may not do. Who may do a thing is in the feature's `Access` class, which the Action asks too.

## Sent once

An answer can be lost after the post was written: the connection drops, the server is stopped. The member finds the text
still in the form, or back in it after a reload, and sends it again. A form that makes something new each time is written
through [`SentOnce`](../../app/Support/SentOnce.php), which writes it once and answers the second time as it did the first.

- **The page names each form it sends** with a random key. On Classic `@csrf` prints it into the form. On Modern
  [`lib/send-key.ts`](../../resources/js/lib/send-key.ts) puts it in a header of what the router sends, and keeps it for that
  address until an answer comes. On another page, or after a reload that does not bring the text back, the same words written anew are meant.
  [`TakeSendKey`](../../app/Http/Middleware/TakeSendKey.php) takes it out of the input.
- **The key counts together with what was sent**, pictures included. Back brings a Classic form back with its old key,
  and other words written in it then are another post.
- **The record is written in the transaction that makes the post**, on the model's `created` event, in the table of the AI tools'
  guard ([mcp.md](mcp.md#written-once)). Of two at once, the second waits on the unique index for the first. It counts for an hour,
  and no longer once the post is deleted. Where a form's outcome can change and leave the row, as a draft in the trash or a place given up,
  the caller says so with `$stands`.
- **What it looks for comes before the write**, so that a limit the first one filled does not refuse the second. The checks of the
  request and of access come earlier still, and may refuse it: nothing is written then either.
- Another answered send to the same address, such as a sticker beside a comment, ends the wait: what was unanswered there gets a new key.
- What a second press cannot double needs none of this: an edit, a place at an event, the one to-do of a message.
  `FormSentAgainTest` lists these, and sends every other form twice.
- What follows the commit, such as a notice, is lost where the server stops in between, and the second time does not make up for it.
- A page opened before the site had this sends no key, and is served as before.

## Surface selection

A feature that serves both Classic and Modern registers one **canonical** route
group (e.g. `/friend/list`); URLs carry no surface, and the retired `/m/*` Modern
URL space permanently redirects to the canonical URLs
([`routes/web.php`](../../routes/web.php)). Apart from those redirects, a route MUST NOT live under `/m/`, carry a `surface`
route default, or use a `.modern.` route name
([`RouteSpaceGuardTest`](../../tests/Feature/Compat/RouteSpaceGuardTest.php)). The
controller is a single class per feature; it picks the surface via
[`SurfaceResolver`](../../app/Support/SurfaceResolver.php):

```php
return $this->respondWith($request, [
    SurfaceResolver::CLASSIC => fn () => view('diary.list', [...]),
    SurfaceResolver::MODERN  => fn () => Inertia::render('diary/list', [...]),
]);
```

[`SurfaceResolver`](../../app/Support/SurfaceResolver.php) holds the order. An Inertia navigation
(the `X-Inertia` header) can only originate from the Modern SPA, which cannot consume Classic Blade,
so it is always served Modern while Modern is served — a Modern session sticks across links; a
deliberate Modern→Classic handoff (the surface picker) goes through `Inertia::location`, a full page
load. Where both surfaces are served, a **phone client**
([`PhoneClient`](../../app/Support/PhoneClient.php)) gets Modern ahead of the member's durable
choice ([`PreferenceKey::PreferredSurface`](../../app/Support/PreferenceKey.php), see
[member-preferences.md](member-preferences.md)): the fixed-width Classic skin is not a phone UI, and
OpenPNE 3 likewise never showed phones its PC layout by default (it served a separate smartphone
layout). `SurfaceResolver` checks a feature's `modern_status` first: anything other than `native`
renders Classic, `modern_only` included. There is no `config/features.php`, so every feature is
`native`.

A phone client is decided server-side — there is no client-side surface switch, so the first
response must already be right — from `Sec-CH-UA-Mobile` when the browser sends it (Chromium
does, unasked, on secure contexts; `?1` is a phone, any other value is not), else from the user
agent (`iPhone` / `iPod`, or `Android` together with `Mobile`). Tablets are not phones: iPadOS
reports itself as Macintosh and Android tablets omit `Mobile`. That is a deliberate divergence
from OpenPNE 3, which sent iPads and Android tablets to its smartphone layout too (its regex was
`iPhone|iPad|Android`) — the motivation is screen size, and a tablet shows the scaled fixed-width
skin acceptably. The gate is a client attribute, so it applies to guests too (login, registration,
password reset, policy pages), and the operator's phone-facing branding is the Modern one
([classic-compatibility.md](classic-compatibility.md)). The way back to Classic on a phone is the
browser's desktop-site mode, which sends a desktop user agent and `?0`; an in-app browser (a
messaging or social app's WebView) offers no such mode, so there a Classic-preferring member is
on Modern for good — accepted, since Modern is the phone surface. The `modern_status` seam
still outranks it: a non-native feature renders Classic on a phone. The surface picker reads and
compares against [`SurfaceResolver::desktopSurface()`](../../app/Support/SurfaceResolver.php) —
the member's choice or the mode's default, without the Inertia and phone gates — so a choice made from a phone edits what the member gets on a
desktop. No `Vary` header accompanies the gate: HTML responses carry Symfony's default
`Cache-Control: no-cache, private`, and the `public, max-age` responses a page references
(app icon, banner image, public files, customizing CSS) are surface-independent; a public page
cache added later must revisit this.

`surface_mode` is a single [`SurfaceMode`](../../app/Support/SurfaceMode.php) value
(`modern_only` | `classic_only` | `classic_default` | `modern_default`) that folds "which surfaces
are served?" and "which surface is the default?" into one setting. It is **DB-authoritative**:
[`SnsSettingKey::SurfaceMode`](../../app/Support/SnsSettingKey.php) in `sns_settings`,
read through [`SnsSettingService`](../../app/Services/SnsSettingService.php), with
`config('openpne.surface_mode')` as the absent-row fallback only (not a competing env
tier). A fresh install has no row and resolves to the config default; the OpenPNE 3
upgrade wrote a `classic_default` row so a migrated site keeps its Classic look. A live site is switched from the
admin panel's Basic SNS settings page or by `openpne:surface-mode`, both through
[`SnsSettingService`](../../app/Services/SnsSettingService.php): the command writes unconditionally,
and the page writes only while the row is still what its dialog read, so a dialog left open never undoes another writer's switch.

### Classic only

`classic_only` is the mirror of `modern_only` for a site that keeps its OpenPNE 3 look everywhere:
Classic is the only surface, a phone client included (it gets the fixed-width skin scaled, as the
OpenPNE 3 PC layout was when a site switched its smartphone layout off), and there is no per-member
way out (there is no `#SmtSwitch`). A member's stored surface choice is not read and
the surface picker is not served, as under `modern_only`; the `preferred_surface` rows stay for a
later mode change.

Modern is never rendered. The two chokepoints are
[`ClassicOnlyHandoff`](../../app/Support/ClassicOnlyHandoff.php), which answers an `X-Inertia`
GET — only a stale Modern tab can send one — with the 409 location reload that Inertia's client
follows as a full page load of the same URL (from `HandleInertiaRequests`, and from the error
renderer for an HTTP error a route middleware raised before the middleware ran; a stale tab's POST
runs, since its author meant it, and the redirect it answers with is what gets handed off, its
flash reflashed across the 409), and
[`ClassicOnlyResponseFactory`](../../app/Support/ClassicOnlyResponseFactory.php), the bound
`Inertia::render()` factory, which answers 404 — so a **Modern-only page** (one with no Classic
twin: the dashboard, the home issues and their month and day pages, `/groups/recent`, the chat
conversations, the Modern-only member config detail pages) is not there, and a new
one is covered without naming the gate. Classic is the OpenPNE 3 surface, and a feature OpenPNE 3
never had needs no Classic screen while Classic's own pages cover the ground; a feature OpenPNE 3
*did* have gets a Classic screen even where OpenPNE 3 had no such page — group talk, which took in
the OpenPNE 3 community timeline, draws that timeline's box ([group-talk.md](group-talk.md#the-classic-screen)).
The JSON endpoints a Modern page fetches (reactions, unread counts, the compose preview, the
Modern-only preference POSTs) are not gated: nothing Classic calls them, and they render no surface.
The push subscribe UI is Modern-only, so no one subscribes under `classic_only` (the Classic header
still reconciles an existing subscription, [notifications.md](notifications.md)).

[`ClassicOnlyCoverageTest`](../../tests/Feature/Surface/ClassicOnlyCoverageTest.php) classifies every
parameterless member GET as Classic-rendered or Modern-only (404), the way
[`ModernOnlyCoverageTest`](../../tests/Feature/Modern/ModernOnlyCoverageTest.php) does for
`modern_only`.

Whether a feature is served
**at all** is a separate, DB-authoritative mechanism — the `sns_settings` feature toggles
([feature-toggles.md](feature-toggles.md)) — which does not use this config. The durable member
choice is writable — the member config page sets it — so a member can opt into
either surface persistently. A post-submit redirect targets the canonical route
name; the follow-up GET resolves the surface the same way as any other request.

Within Modern there is one frame around every page, the same for every site and member, a
signed-out visitor getting it without the member-only parts. See
[modern-frame.md](modern-frame.md).

## Surface responsibilities

**Classic** owns OpenPNE 3 URL / HTML / layout / theme / form compatibility and
calls the shared module for behavior. Its OpenPNE 3 `<body id="page_{module}_{action}">`
hook is derived from the route parity, not held in the controller — see
[classic-compatibility.md](classic-compatibility.md).

**Modern** owns the new product experience, mobile UX, Inertia props, and React
components. It does not have to cover every Classic feature at once. Every non-auth Modern page renders inside the default
Inertia layout ([`MemberLayout`](../../resources/js/components/member-layout.tsx),
wired via `createInertiaApp`'s `layout` option in
[`app.tsx`](../../resources/js/app.tsx)): nav chrome plus the page frame
([`MemberFrame`](../../resources/js/components/member-frame.tsx)), which owns the
single `<main>`, the hub header (h1 = nav label, tabs, primary action), and central
flash. The shell and the frame, never a page, also own the positions a package may draw
into ([layout-hooks.md](layout-hooks.md)). Per-section defaults live in the chrome registry
([`lib/member-chrome.ts`](../../resources/js/lib/member-chrome.ts)) — the same
source the nav reads, so nav labels and hub headings cannot drift. The layout
resolves that chrome once and hands the result to both the shell and the frame. What the
frame draws from it — the phone header, the bottom tabs, the drawer, the desk-width place bar —
is [modern-frame.md](modern-frame.md). A hub's h1 is read and not drawn, the phone
header and the place bar naming the hub instead. The action button is desktop-only: on
mobile the registry's `action` is the extended FAB
([`ActionFab`](../../resources/js/components/action-fab.tsx)) floating above the
bottom bar, and an `embedded` page, having no heading row, has only the FAB. That mobile chrome recedes as a signed-in member reads: scrolling down
slides both bars away and collapses the FAB (one shell-level listener,
[`useScrollDirection`](../../resources/js/lib/use-scroll-direction.ts)), and one
scroll up brings all of it back. Only the reader's own scrolling counts — a scroll
the browser makes on its own (a history restore, iOS reporting a stale position
after Inertia's scroll to the top) leaves both bars standing until the reader's
first touch, wheel or key on the page. A bar the keyboard stands on keeps them all until the
focus has moved on or a finger takes over. A page the registry marks `form` keeps its chrome
throughout, which makes that flag a behavior contract — a full-page edit / create /
settings / confirmation screen is a form; an inline comment box, a search row or a
hub's instant-save controls are not.
The registry's `compose` flag (which implies `form`) marks the screens whose
job is writing one thing — creating and editing a diary, a topic, an event, a
message, and posting to the timeline. Below lg those become a full-page sheet: the
top bar carries a close control (in-app history, else the registry's context) plus the page's
own action(s), portalled in by
[`ComposeSheetAction`](../../resources/js/components/compose/compose-sheet-action.tsx).
A form that submits natively wires them as external submitters
(`form={COMPOSE_FORM_ID}`, so the browser runs its constraint validation); the
message pair keeps its explicit send/draft click paths, which its forms never routed
through native submit. The bottom bar is not rendered, and the sheet is one surface:
the bar draws its bottom hairline only once content has scrolled under it
([`useScrolled`](../../resources/js/lib/use-scrolled.ts)), and the panel drops its
card chrome — both back at lg, where the page is a page again. Desktop (lg+) is unchanged, and every other form keeps the
phone header, naming its context's last item in the middle as text, or showing the mark alone when
it has no context.
The registry's `conversation` flag marks a room a member stays in, reading and
writing in the same place — group talk and a direct message room. Below lg it holds its
chrome still: the header and the bottom tabs stand while the room is read, and the tabs
leave only while its composer is engaged ([modern-frame.md](modern-frame.md), "The bottom
tabs"). Its composer takes `--modern-bottom-offset` as the last of its own padding instead
of standing on it, so the composer reaches the foot of the screen at every scroll position.
Anything left under it — the tabs sliding away, the home-indicator strip — is a band the
conversation shows through; a room with no composer to stand there takes that strip back
itself. Its header is the ordinary one — a conversation is somewhere you go into, not a
sheet you close.
**A page renders only its content** (no own `<main>`, heading only outside the
registry's hub modes, no FlashMessage — `MemberFrameGuardTest` enforces this);
deviations are registry entries, or
`Page.layout = (props) => ({ chrome: {…} })` for one-offs.
Modern pages build on the shared primitives in
[`components/ui/`](../../resources/js/components/ui) (Button, Input, Field, …) and the
semantic design tokens in [`app.css`](../../resources/css/app.css), not bare controls or
raw Tailwind palette, so a page is dark-correct and re-themeable by construction. Two guards
enforce it: `RawPaletteGuardTest`, a regex over every `.tsx` that also refuses bare white and black,
and `shadcn/no-raw-colors`, which reads the class sites it can resolve and names the declared tokens.
A styled ui component takes its look from its variants, and `className` on one carries layout, plus
what its contract names (`shadcn/no-restyle`); the unstyled Radix slots — a trigger, a close — are
dressed by their caller.

**Admin** may use plain CRUD for simple, non-behavioral master data
(labels, categories, basic config). For SNS-meaningful operations — anything with
a side effect, such as deleting a diary/comment/member, approving a join request,
or member withdrawal — it calls the shared **Action**, so cleanup and side
effects are not bypassed.

The admin panel authorizes through the administrator gate alone, not the member
checks: its acting member is an administrator, who must not pass for the author.
A `Delete*` Action that gates on the acting member therefore splits in two:
`__invoke(Member $actor, …)` keeps the frontend's author/actor check, and an
author-less `purge(…)` core holds the actual deletion + cleanup. Member adapters
call `__invoke`; the admin controller calls `purge` directly (the gate is the
authorization). The cleanup
lives once, in `purge` — or in a private core both call, when the actor check
must run under the cleanup's own lock (`DeleteGroup`). Member withdrawal is the
same shape: `WithdrawMember` has no per-actor check, and each caller — the panel
(the gate authorizes; it passes its administrator for the log) and the
member-facing withdrawal flow — is its own adapter.

## When to use this contract

Apply it when a feature: appears on both Classic and Modern; is triggered from
both admin and member UI; has an effect beyond a single row; touches files,
notifications, unread state, counters, access control, public visibility, or
OpenPNE 3 compatibility behavior; or needs a validation/query/serialization shape
shared with Inertia or a future API. Do not force the full pattern onto a small
one-off setting screen of the admin panel.

## Authorization and visibility

Authorization is part of the feature contract, not a view concern.

**Decide first whose content it is.** What members write is one of three kinds, and the kind says who
may read it:

| Kind | What | Who may read it | Rule |
| --- | --- | --- | --- |
| A member's | diary, timeline post, profile value | the member, and whoever is within its `Visibility` and not blocked by them | `PostAccess`, `ShowProfile` |
| A group's | talk, topic, event, calendar entry | the group's members, or every member where the group lets everyone read | `PostAccess`, `GroupCalendarAccess` |
| A group's, for its members alone | to-do | the group's members, also where the group lets everyone read | `GroupTodoAccess` |
| A message | direct message | its sender and its recipients; a draft, its sender alone | `PostAccess`, by `DirectMessageAccess` |

Everything written as a post is an [`App\Models\Post`](../../app/Models/Post.php) that names its
[`PostKind`](../../app/Features/Post/PostKind.php). `PostAccess::canView` takes any of them, a comment or a reply
included, and puts the question to the post at its root; `PostScope` is the same rule for a list.

What hangs on one of them (a comment, a reply, a picture, a file, a link card, a poll) has no rule of
its own: it asks the rule of what it hangs on. A new feature picks a kind and calls that kind's rule.
One that seems to need a rule of its own is a reason to look at the design again. The exceptions there are:

- An avatar is shown to guests, and to every member its owner does not block.
- A group's top image is shown to every signed-in member, as the group's page is.
- A file from the upload box follows its owner's blocks, not the post its address is pasted into
  ([attachments.md](attachments.md#upload-box)).
- A picture on a timeline reply is also refused to a member the replier blocks.
- An age has a visibility of its own ([member-profile.md](member-profile.md)).
- Someone who may no longer read a page can still open the Classic page that deletes their own
  comment there, and sees that comment alone.
- An administrator reads posts in the admin panel ([administrators.md](administrators.md)).

- **Policies** answer "can this actor perform this operation on this object?" An
  adapter gates a mutation through a Policy or capability check (for a post, `PostAccess`) before calling the
  Action; an Action reachable from several surfaces may also assert critical
  capabilities itself.
- **Queries** answer "which objects can this actor see in this workflow?" A read
  Query bakes in its visibility constraints (`public_flag` equivalents,
  friendships, blocks, membership) rather than returning a broad set for the UI to
  filter. [`ListDiaries`](../../app/Features/Diary/Queries/ListDiaries.php) is the
  reference: it delegates to
  [`PostScope::by`](../../app/Features/Post/PostScope.php), which
  short-circuits when the owner blocks the viewer, then constrains
  `visibility <= clearanceFor(viewer, owner)`.
- **Who asks about blocks row by row.** A list that stops at a page keeps the block as a `NOT EXISTS`
  (`BlockLookup::excludeOwnersBlockingViewer`): it is asked of the few rows read, and dropping it for a
  viewer nobody blocks measured no faster at 1M posts. A query that walks the membership (a broadcast's
  audience, the mention and recipient pickers) reads the blocked ids first
  (`excludeBlockedBetween`): for an author 300 members block, 0.7 s → 15 ms on MySQL 8.4 and 8 s →
  11 ms on MariaDB 10.11 at 20,000 members. A broadcast runs for longer than that read stays true, so
  the block is asked again later: by the notification's own `shouldSend`, or for a group's posts chunk
  by chunk in `GroupNewPostFanout`.
- **A guest is a viewer too.** Where a feature has a guest-reachable screen, `?Member`
  runs the whole way through the Query and its row-level twin, and the guest threshold is
  `Visibility::Open` **and** the feature's web-public switch, `DiaryVisibility::allowsWebPublic()`. The switch belongs in the scope and the
  row check, not in the controller: images and other bytes are fetched by URL through
  [`FilePolicy`](../../app/Policies/FilePolicy.php), which no page mediates, so a
  controller-only gate would leave a published URL readable after the switch went off.
- **A read with no viewer at all** tightens the rule rather than relaxing it. The daily home issue
  is one page for the whole membership, so its candidate queries carry only what **every** member
  may read and drop the per-viewer half of each feature's scope — the block filter has no viewer to
  apply for, and the page reapplies it when it resolves each row
  ([home-issues.md](home-issues.md)).
- A guest-reachable route MUST still carry `auth.session`: without it a session
  whose password hash is stale keeps a non-null viewer, and every gate on the page
  reads that viewer's clearance (`PublicRouteBoundaryTest`). Every other
  member-realm route MUST send a guest to `/login` (`GuestBounceSweepTest`).

**A block hides the blocker's own space from the member they blocked, not what the blocker writes in
someone else's.** Every page about the blocker answers that member with 404
([`MemberPolicy::access`](../../app/Policies/MemberPolicy.php), asked by
`Controller::memberSubject`), and the blocker's diaries and top-level timeline posts drop out of
every feed and 404 on their own page. What the blocker writes in a place that is not theirs alone
stays visible: replies in another member's timeline thread (a thread is judged at its root),
comments on another member's diary, a group's topics and events and their comments, talk messages,
and a direct-message conversation ([group-talk.md](group-talk.md#history-carries-no-per-row-filter),
[direct-messages.md](direct-messages.md#a-conversation-is-two-arms-over-one-table)).
[`FilePolicy`](../../app/Policies/FilePolicy.php) judges a member's own files and a timeline post's
pictures by their author, so the blocker's avatar and reply pictures are refused even on a row that
shows; attachments on topics, events, comments, talk and direct messages follow their place and
show. A notification about something written (a post, a comment, a reply, a mention, a talk or
direct message) is not sent across a block in either direction
([notifications.md](notifications.md), [timeline.md](timeline.md#notifications)); a group's
sub-admin appointment and admin transfer request are sent regardless.

**A block on a member covers every AI account they own**, the ones made after it included; the
owner is looked up on each read, so no extra row is stored, and lifting the block uncovers
every account that has no row of its own. **A block a member made counts as made by every AI account
they own** in the same way (`BlockLookup::idsBlockingAs`): the member they blocked does not open the
account's page or posts, write it a direct message or be answered by it, and blocking severs the
accounts' friendships with that member as it severs the owner's. An owner who blocks an account of their
own blocks that one alone: it does not block itself, nor do its siblings block it. Neither runs upwards: a block on an
AI account stops at that account, and a block an AI account made is not its owner's. The block list
shows the rows the member made (`BlockLookup::blockListNames`), so an AI account can still be blocked
on its own.

A relation lookup exposed as a feature primitive is **named by direction and
use**, because a block is one-directional. [`BlockLookup`](../../app/Features/Block/BlockLookup.php)
distinguishes the unary boolean by direction:
`ownerBlocksViewer($owner, $viewer)` (one-directional visibility) vs
`hasAnyBlockBetween($a, $b)` (bidirectional interaction gate). A direction-ambiguous
name like `isBlocked` is avoided. The second refuses a direct message and a friend request whichever of the two
made the block. A comment, a reply, a reaction and a vote ask only whether the reader may read the post, so someone
may still comment on a diary of a member they block.

## Side effects

Actions own a feature's side effects. Controllers, views, and admin screens
do not independently send mail, update unread state, delete files, or repair
counters.

- Synchronous invariants and compatibility cleanup that must commit atomically run
  inside the Action's `DB::transaction`.
- Cross-feature notifications are **events emitted from the Action**, handled by a
  listener. [`SendFriendRequest`](../../app/Features/Friend/Actions/SendFriendRequest.php)
  dispatches [`FriendRequested`](../../app/Features/Friend/Events/FriendRequested.php)
  (a `ShouldDispatchAfterCommit` event) inside its transaction;
  [`app/Listeners/Friend/NotifyFriendRequested`](../../app/Listeners/Friend/NotifyFriendRequested.php)
  handles the notification. Mail and other slow or retryable work belong behind the
  event/listener (a queued job), never in a controller.

## Testing

Test thickness sits on the shared module, and UI tests stay thin — the same full
behavior is not re-asserted per surface when a shared Action or Query owns the
invariant.

| Layer | What its tests cover | Example |
|-------|----------------------|---------|
| Actions | mutation, transaction, side effects, cleanup | [`tests/Feature/Friend/Actions/`](../../tests/Feature/Friend/Actions) |
| Queries | visibility, filtering, ordering, pagination | [`tests/Feature/Diary/Queries/ListDiariesTest.php`](../../tests/Feature/Diary/Queries/ListDiariesTest.php) |
| Feature primitives | ordering / direction invariants | [`tests/Unit/Support/VisibilityTest.php`](../../tests/Unit/Support/VisibilityTest.php) |
| Listeners | notification dispatched on the event | [`tests/Feature/Friend/Listeners/`](../../tests/Feature/Friend/Listeners) |
| Classic adapter | route compatibility, redirects, key HTML hooks | [`tests/Feature/Diary/Classic/DiaryRoutesTest.php`](../../tests/Feature/Diary/Classic/DiaryRoutesTest.php) |
