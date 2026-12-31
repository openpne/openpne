# The Modern frame

The chrome around every Modern page: the phone header, the bottom tabs, the menu drawer, and at
desk width the sidebar, the site-color line and the place bar. There is one frame.

Which surface a request gets (Classic or Modern) is a separate, earlier question — see
[feature-modules.md](feature-modules.md). What a screen *is* (a hub, a form, a compose sheet, a
conversation, the place it is inside) comes from the chrome registry in
[`lib/member-chrome.ts`](../../resources/js/lib/member-chrome.ts); this document is what the
frame draws from those answers.

## The phone header

Below `lg`, [`TopNav`](../../resources/js/components/top-nav.tsx) speaks one grammar on every
screen class: the site mark, which leads home, then the name of the part of the site the reader
stands in, with the site color as a 4px line atop the row. Every name, the site's included, stands in
one column at the middle of the row in one type. Only a place's name can be pressed.

[`headerOf`](../../resources/js/lib/member-chrome.ts) chooses that name for both the header and the
place bar, and [`HeaderName`](../../resources/js/components/header-name.tsx) draws it in both. The
header ends in the menu, which the search of a talk, of the list of rooms or of the conversations stands
beside, a talk's own notifications too; there a name too long for the middle
runs toward the site mark. There is no back control: swipe, the browser and the site mark are the ways
out. A compose sheet keeps its own header and draws no bottom tabs
([feature-modules.md](feature-modules.md), "Surface responsibilities").

## The site's logo

The mark is the square logo, or a badge of the brand color with the site's initial. Where the mark
stands beside the site name (the sidebar, the menu drawer and the login screens), an uploaded wide logo takes the
place of both ([`BrandLockup`](../../resources/js/components/brand-lockup.tsx)). Each logo may have a
version for dark mode, which is never used without its counterpart. They are set in the look editor
([look-editor.md](look-editor.md)).

## Place sections

A group's and a member's sections are listed in
[`lib/place-sections.ts`](../../resources/js/lib/place-sections.ts), and the registry entry of every
screen inside a place, its forms aside, names the place and the section it stands in; the page
itself declares nothing. Pressing the place's name opens its sections as tiles. The phone header's
name and the desk place bar's are both mounted at every width, each holding its own panel and open
state; what differs by width is the trigger and where the panel hangs, never what it lists or how it
closes.

A screen inside a place with no section of its own marks the nearest. A conversation stands in its
counterpart's place but in none of its sections, so no tile is marked. The participants page leads
to its event from the head of its body, the one level above it that the tiles do not offer.

## The bottom tabs

[`BottomNav`](../../resources/js/components/bottom-nav.tsx) is a signed-in member's shortcut below
`lg`, with the tabs an administrator chose ([look-editor.md](look-editor.md), "The menu"). Its one mark is a dot on the notifications tab: a dot can be answered by emptying one screen,
which is not true of the counts cleared a room at a time, so those counts stay on the drawer's
entries. The dot cannot print how many, so the count is in the tab's accessible name. On a site with no notifications tab the
header's *Menu* button carries both.

A conversation holds its chrome still. The composer pins the screen's foot, so a bar hiding on
scroll frees no space, and the header is what names the room, which matters most mid-scroll. The tabs
stand while the room is *read*; only focusing the composer takes them away, over the same 200ms the
composer takes to descend, and the bar stays mounted through that so it slides rather than blinks.
Both change the composer's height, and a reader at the foot is held there through it (below).
Sending leaves the focus in the field, so the keyboard stays for the next message and the tabs stay away
until the reader leaves the field.

iOS may leave the page panned after its keyboard is gone, on the pages visited next too, and what is
fixed or sticky then stands in the middle of the screen.
[`viewport-pan.ts`](../../resources/js/lib/viewport-pan.ts) measures what is left over, on iOS only, and
the utilities `top-screen`, `bottom-screen` and `inset-screen`
([`app.css`](../../resources/css/app.css)) take it out: pin to the screen's edge with them, not with
`top-0`, `bottom-0` or `inset-0`.

A conversation does not scroll the window. It scrolls in a box laid over the part of the screen that is seen
(`data-page-box` in [`app-shell.tsx`](../../resources/js/components/app-shell.tsx), `page-box` in `app.css`),
and what asks for or sets its place goes through [`page-box.ts`](../../resources/js/lib/page-box.ts), not
`window`. The reason is the phone's keyboard, which lies over the page and shrinks no part of it. On iOS a
script that scrolls the page out from behind it moves the visual viewport, not the page, and a page made
longer to allow for that takes the scroll back once it is made shorter again.

- The phone header stands outside the box, which starts below it. In an app on the Home Screen, iOS blurs what
  scrolls at the top of the screen, a header that sticks there included. Every screen has also been seen blurred
  until the app was closed, for a reason not found. By WebKit's source the blur may be left out where something
  opaque is fixed at the top edge, which it looks for only until the first touch. So `app.blade.php` writes one,
  `#under-the-clock`, there from the first paint, and nothing removes it or covers it as a page opens; that this
  helps has not been seen on a device. It stands below `lg` only, so a wide tablet is not covered.
- While the composer is written in, `viewport-pan.ts` sets `--seen-top` and `--seen-height`, and the box ends
  at the keyboard. The composer is stuck to the foot of the box and knows of no keyboard.
- [`use-foot-held.ts`](../../resources/js/lib/chat/use-foot-held.ts) keeps a reader near the foot as far from it
  as they were, whenever the box or what is in it changes height. It waits while a press is on, whose click
  would otherwise land on something else.
- Inertia notes the place of a scroll region and puts it back a frame or more later, after every read in the
  background too. The box takes that only on a return in the history or a reload; otherwise a reader who moved
  in between would be taken back.
- The window has nowhere to scroll, so the scroll keys are passed on to the box.

No desktop browser imitates that keyboard: a change here is checked on a real iPhone, in the browser and in
the app added to the Home Screen.

## Under a finger

- A row of the timeline opens its post wherever it is tapped, apart from what answers a press by itself. With
  a cursor only the time and the count of replies do, since its words are there to be selected. A tap beside an
  open menu only puts that away ([`tap-puts-away.ts`](../../resources/js/lib/tap-puts-away.ts)).
- A search leaves its field as it is sent
  ([`put-keyboard-away.ts`](../../resources/js/lib/put-keyboard-away.ts)), so that the keyboard does not stand
  over the results. Its field is an `<input type="search">` in a form of its own.
- What sends a comment stands right under its field
  ([`comment-tools.tsx`](../../resources/js/components/compose/comment-tools.tsx)), and is kept above the
  keyboard while the field is written in ([`send-in-sight.ts`](../../resources/js/lib/send-in-sight.ts)). What
  is attached goes between the two, only once there is any.
- A text link or a checkbox that stands by itself takes `touch-room-*` (`app.css`), which widens where it can
  be pressed and moves nothing. One inside a running text does not.
- Two buttons that undo or refuse what the other does (accept and reject, delete and cancel) are 44px high and stand 20px
  apart, and links one under the other are 36px high each (`pointer-coarse:`): with a finger that lands 4 mm off on average,
  the wrong one is hit far less often.

## While a page is on its way

What was pressed is shaded at once and stays so until the page it asked for is there, and from a tenth of a second on the
site-color line empties and fills again ([`visit-mark.ts`](../../resources/js/lib/visit-mark.ts)). It hears every visit that is
not in the background, so a new link or button needs nothing for it. A link pressed again within five seconds
is not asked for again, which would throw away the answer on its way. A write by `fetch`, as in a conversation, is no
visit: it shows its own state, or calls `showOnItsWay()`.

## With a keyboard

- **Tab follows the writing.** What is written comes first and what sets it after, wherever that is drawn: the
  formatting buttons and the input method stand over the text and follow it, as a field's visibility does. A row of
  formatting buttons is one stop, with the arrow keys inside it
  ([`use-one-tab-stop.ts`](../../resources/js/lib/use-one-tab-stop.ts)). Alt+F10 goes there from the text, and so
  does Shift+Tab from the first cell of a table, which Tab does not leave.
- **Ctrl+Enter (⌘Enter) sends the form that is written in**, in the admin panel too
  ([`submit-key.ts`](../../resources/js/lib/submit-key.ts)). A new form needs nothing for it but a submit button.
  Put a `SubmitKeyTip` on the button where members write to others.
- **Enter in a one-line field of a post goes on to the next field**
  ([`enter-goes-on.ts`](../../resources/js/lib/enter-goes-on.ts)), as the browser would send the post half written.
  The place of an editor that is still loading counts as one, or what is typed next would choose a visibility.
  A login, a search and a settings form keep the browser's Enter.
- **A page that is there to be written on opens in its first field**, with a cursor only: under a finger the soft
  keyboard would cover the rest.
- **A button that goes with its item hands the focus on** (`focusAfterRemoval` in
  [`return-focus.ts`](../../resources/js/lib/return-focus.ts)).

## By ear

- **A page that brings a notice says the notice, then its title** ([`page-announcer.tsx`](../../resources/js/components/page-announcer.tsx)).
  Two live regions that change at once leave some screen readers with the later one alone.
- **What was sent is said** ([`chat-arrivals.tsx`](../../resources/js/components/chat-arrivals.tsx)): in a conversation the only
  other sign is the row it adds.
- **An empty cell of a grid is short or silent.** A day with nothing on it says its date alone, a month with nothing in it
  is left out, or the few that hold something are looked for among them.

## The menu drawer

[`NavDrawer`](../../resources/js/components/nav-drawer.tsx) is the header's mirror, and its foot
carries the profile and sign-out rows, since the phone bars carry no account menu. In an installed app
([`standalone.ts`](../../resources/js/lib/standalone.ts)), which has no address bar, a row above them copies
the page's link; at desk width the account menu does. The menu of a diary, a topic, an event or a timeline
post offers its own link everywhere.

## Unsaved writing

A page holding writing that is not saved asks before it is left. The form calls
[`useUnsavedGuard`](../../resources/js/lib/use-unsaved-guard.ts) with whether it holds any, and
[`unsaved-guard.ts`](../../resources/js/lib/unsaved-guard.ts) catches the ways out: a link or a
sign-out, back and forward, and the document's own unload, where the browser asks in its own words.
A form where a member writes text of their own calls it: the compose sheets, the comment and reply
boxes, the composers of talk and direct messages, the profile, an AI account's profile, a group's
settings, an invitation, the friend request page, the note sent with a request and a group's calendar. A settings form of choices alone does not.

- A new form counts what was written, not a picker moved. Choosing the input method is a saved
  preference, so on a blank page it is nothing to lose.
- A control that plays something before it navigates, as the sheet's close does, awaits
  `confirmLeave()` first.
- Classic asks nothing: its pages are whole documents, so the browser's Back returns to one with
  its text still there.

What nobody was asked about does not cost the writing either: a reload, a tab the phone put away, a
sign-in that ran out, a browser that crashed. [`useKeptWriting`](../../resources/js/lib/use-kept-writing.ts)
keeps what the member changed in the browser's `localStorage` while the form holds it, and the form
opened again has it back ([`kept-writing.ts`](../../resources/js/lib/kept-writing.ts)). The forms of a
diary, a topic, an event, a comment, a timeline post and its replies, talk, direct messages, the
profile, a group, an invitation and a friend request do.

- It is gone once it is sent, once the member says to leave the page, at a sign-out or a withdrawal,
  when another member opens a Modern page signed in on the same browser, and after seven days. What was
  sent but not answered when the page ended comes back, as nobody knows whether it arrived. Sent again as it
  is, it is written once ([feature-modules.md](feature-modules.md#sent-once)).
- A new entry is kept whole, so that who will read it and its format come back with the text. Of an
  edited one only what was changed is, and its format.
- Two tabs keep apart: a form asks the other tabs over a `BroadcastChannel` before it takes anything
  up, and what another one still holds is left to it. Its own from before a reload goes first.
- Files are not kept, and the form says so. Neither is a form filled from a talk, whose words are
  other members' too.
- A long form says that the writing is back, as nothing else tells it from what is saved, and can
  put it away. When the entry was changed in between, it says that as well.
- A form whose text is read once, at mount, as the body editor's is, takes `replaced` as its key.
- Classic keeps nothing.

## Back over an open layer

On Android Back closes what is open over the page, one layer at a time, and only then leaves the page.
[`ClosesOnBack`](../../resources/js/components/ui/closes-on-back.tsx) stands inside the dialog, sheet, menu and popover of
`components/ui` and the confirmation, listens to the browser's `CloseWatcher` and passes Back on as Escape. A layer built
on Radix directly needs one of its own. A dialog that refuses Escape for what is written in it has the page's guard ask.
An iPhone's swipe tells the page nothing, and leaves it.

## Back after a write

A write that ends the page it is sent from, a post made in a form of its own or a post deleted from its page, is sent
with [`spent()`](../../resources/js/lib/spent-page.ts): what the site answers with takes that page's place in the
history. Otherwise Back shows the empty form again, or the deleted post with "Not found" over it. An edit is not one,
as its form can be read again. Nor is a deletion from a list.

## The installed app

An app on the Home Screen has no address bar, no reload button and no tabs, and on an iPhone no gesture to
reload either. A screen must not need one of them:

- **A screen come back to after five minutes reads itself again**
  ([`refresh-on-return.ts`](../../resources/js/lib/refresh-on-return.ts)), in a browser too. A form does not, and
  the settings pages count as forms, since some show a code only once; nor a page holding unsaved writing or an open
  dialog, nor a list with more parts that is scrolled down, which would go back to its first part.
- **A refusal leaves the page standing** and is said in a dialog
  ([`http-error-dialog.tsx`](../../resources/js/components/http-error-dialog.tsx)). A form sent after the login ended
  is answered 401 rather than sent to the login page (`bootstrap/app.php`), so what was written can still be
  copied; signing in from the dialog leads back to the same page. A write from a tab that another member has
  signed in beside is answered 409 the same way ([security.md](security.md#a-page-drawn-for-another-member)).
- **A document that stands alone has a way on.** Every error page links to the front page, and 500 and 503 to
  themselves. When a script of the app cannot be fetched, `app.blade.php` shows a line with a link to reload
  in place of an empty page.
- **A file goes to the share sheet** on an iPhone ([attachments.md](attachments.md), "In the app on an iPhone").

## Desk width

At `lg` and up no header stands. The site-color line runs full width over the sidebar
([`LeftNav`](../../resources/js/components/left-nav.tsx)). A page under `pages/` takes no `lg:` or
`max-lg:` class of its own, apart from the few listed in `tests/js/eslint.config.js` that held one already:
the frame and the shared components answer to the width.

Wherever `headerOf` names something other than the site, a compose sheet included, that name stands
again at the head of the content column as a sticky place bar
([`PlaceBar`](../../resources/js/components/place-bar.tsx)); a place a member can open adds its
face. Content starts 32px below the bar on every screen that has one; a screen with none keeps the
frame's own 32px above its content (16px on a phone and a tablet, where the bar is the header itself). A hub's action stands at the end of the bar, as its h1 is not
drawn; a screen whose h1 is drawn keeps its action beside the h1. A talk's search stands at the end of
the bar all the same, since the talk opens at its foot, away from the h1, and that of a hub before its
action.

The bar is one height on every screen that has one, and the shell publishes it there as
`--modern-place-bar`. Whatever sticks below the bar adds it to its own offset (`top-below-place-*`),
an anchor adds it to its scroll margin (`scroll-mt-below-place-*`), and a focused control in
`<main>` outside a sticky element takes it, with the phone's header and bottom tabs, as its scroll
margin. A screen with no place bar leaves the variable unset. What floats above the bottom tabs or the composer
counts as well, as `--modern-over-foot`: the shell sets it where it draws the action button on a phone, and a
floating control of a page's own is marked `data-over-foot`.

A form the server refused is brought to its first refused field
([`focus-first-error.ts`](../../resources/js/lib/focus-first-error.ts)), which the field's own `aria-invalid` finds.

## Content kinds

These take a kind's glyph from [`CONTENT_KINDS`](../../resources/js/lib/content-kinds.ts): the nav
sections, a group page's section headings, a member page's group and people headings and its diary
cards, the mark over a story in a day's issue, the rows of its month page, the notifications, and a
place's section tiles. The mark takes the kind's word from there as well, and a new kind, or a new
list that mixes kinds, takes both from there too. The mark
([`KindMark`](../../resources/js/components/kind-mark.tsx)), in a dense row as on a card, always
prints the kind's word beside the glyph, which is decorative. A glyph that does not name a kind,
such as a member count or a button's camera, is not read from the table.

## Signed-out visitors

A guest gets the same frame with the member-only parts left out:

- No bottom tabs and no menu. The way in to `/login` stands where the menu does: at the end of
  the phone header, and in the sidebar at desk width.
- A hub drops its write action and every tab a guest cannot open. The diary hub keeps All, the
  way back from a search.
- Inside a place the header and the place bar name it as text, with no face and no sections to
  open, since most of a member's sections, and their page unless it is web-public, sit behind
  the login wall.
- No link points at a member's page. An entry's byline leads to the author's entries, and a
  commenter's name is text.
- A web-public profile is the member page with the heading and the profile fields alone
  (`MemberPageSerializer::guestPage()`).

## A link pasted elsewhere

A chat or a social network that is given a link fetches the page signed out and draws a preview from
its Open Graph tags. [`app.blade.php`](../../resources/views/app.blade.php) prints the same ones on
every page: the site's name, its title and its 512px icon. Only a page that sends a `linkTitle` prop
is named by it, and only a diary does, while a guest may read it.

- **The prop is decided for a guest, whoever is reading.** A browser's own share sheet may read the
  tags of the page the member has open, so a title only members may see must not be in them for a
  member either.
- **An entry behind the login wall says the same as one that does not exist.** Both send the guest to
  the login page, whose tags are the site's. No page carries `og:url`, which there would name the login
  page in place of the link.
- **The tag follows the visits.** Inertia changes pages without loading a document, so
  [`link-preview.ts`](../../resources/js/lib/link-preview.ts) rewrites `og:title` on each one, a refused form included.
- **A site that writes its own gets only its own.** Where the administrator's HTML for `<head>` holds
  an `og:` or `twitter:` title, image or description, none of these are printed: a reader that prefers
  Open Graph would otherwise pass over a site's `twitter:` tags for ours.

## What the member and group pages may not do

`/member/{id}` renders `member/show` and `/groups/{group}` renders `group/show`. Both
gather several sources onto one page, under one contract:

- **Read-only projection.** The page re-arranges what the viewer already reads, through each
  source's own viewer-scoped query and at the same clearance.
- **No new capability rides the page.** Every row comes from a source the viewer already reads
  on that source's own screen, and each file is asked through
  `FilePolicy` when it is served ([`ImageController`](../../app/Http/Controllers/ImageController.php))
  — a parent's read gate is not a permission on the bytes hanging off it. The group page asks
  per file while it builds its picture rows as well.
- **Nothing is stored for it.** The page reads the rows every other screen reads and writes none
  of its own.
