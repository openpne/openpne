# Use without a connection

A member can keep what they read on their own device. With no connection the site then still opens: the
home, posts, notifications, groups, messages and talk are shown as they last were. What the member
writes in talk is sent once there is a connection, and a comment begun stays in its field. It is off
until the member turns it on, on that device, in the settings; the site can take the choice away with
**Features > Use without a connection** (`feature_offline_enabled`). For everyone else nothing changes:
`sw.js` has no fetch handler and nothing is stored.

Only the Modern look. Only talk is sent later. A sign-up, a vote or a changed setting depends on what
others did meanwhile, so it is made only with a connection.

## Who does what

| | |
|---|---|
| `public/sw-offline.js` | Owns all that is kept: the database `openpne-offline` and two caches. Answers a page when the site does not, and sends what waits |
| `resources/js/lib/offline/device.ts` | Turns it on and off, asks the worker, and says when to refresh and send |
| `resources/js/lib/offline/outbox.ts`, `draft.ts` | The messages that wait and the comments begun, for the screens |
| `GET /offline/pages` | A stamp for each page and talk to keep (`PageStamps`). Asked first |
| `GET /offline/talk` | The talks named in `only`, or the latest 20, with their latest messages, as their pages would open now, and the built files to keep |
| `KeepPageForDevice` | Says of each page whom it was made for, and makes one read to be kept leave no trace |

`sw.js` loads the other part when it is registered as `/sw.js?offline=1`. A page never opens the
database, so there is one place to empty.

## Reading

No screen is made a second time for this. The worker keeps the document of `/`, with what every page
carries (Inertia's `sharedProps`), and the props of each page by its address. When the site does not
answer, or has not within five seconds, it makes the page of the two, with `keptAt` for the line that says
how old it is. An address it does not keep opens `offline/missing`, which tries again by itself. A
partial reload gets no stand-in: a whole page in its place would show rows twice.

A page of another version of the site than the files kept is not shown, as they could not draw it. After
an update the new files come first, then the document with the home, then the rest, so that the site
still opens when the line is lost in between.

A page being opened is asked for by the browser itself (navigation preload). A worker's own request does not
say that a page is being opened, and the admin panel and the consent screen let nothing else in.

`READ_PAGES` in the worker names what may be kept. Beside what the site lists, that is what the home links
to and the last 30 pages the member opened. A new screen for reading is added there and to
`OfflineFiles::PAGES`.

### Keeping it true

The device never decides who may read what. It reads each page from the site as the member, and one that is
refused or not found leaves the device. This happens at most every fifteen minutes while a page is open.

Reading every page each time would be about a hundred requests. So a refresh begins with one, to
`/offline/pages`, which tells a stamp for each page and each talk. What has the stamp it had is not read
again for a day. When nothing is new, that one request is all. The rules for a stamp:

- It changes with whatever someone can **take away**: a post, a picture, a comment, a reaction, a reader's
  right. When a page begins to show something else that can be taken away, add it to `PageStamps`.
- The page of one post shows something of others too: a card of the diary it links to, an excerpt in a
  notice. Its stamp holds theirs, by what the viewer may see of them now (`PageStamps::cites`).
- The home and the lists stand for what they list, so theirs is made of the stamps of those.
- It need not change with the rest, such as an author's new name. That arrives within a day.
- A page the viewer may not open has none, and the device asks for it, to be refused. Nothing says why it
  is gone.
- Whatever happens out of the viewer's sight changes none. So a stamp is no number that others move: it
  is keyed, and it is made only of what the viewer may see.

`PageStamps` asks who may read what of the rows as they are, by the rules of the pages themselves.
`PageNumbers` tells whether a post changed inside: how many rows hang on it and the newest of them, some
eighty small queries for all pages together. A log that gives each change a number was tried in its
place. It saves about a fifth of the time of one short request, and everything that writes has to tell it,
also deletions made by the database itself. Where one place forgets, what was deleted stays on the device.

A few pages have no stamp and are read each time while they are among those the member opened last: the lists
of past issues and the review of a year, which is not kept before the member opens it. So is a home of
digests (`ModernHome::WhatsNew`).

A time is stored by the second. A row of the last two seconds is therefore told as changed once more at the
next refresh.

When the member deletes, edits or leaves something on this device, the worker sees the request
(`TAKES_AWAY`) and refreshes the pages two seconds later instead of at the next turn. On another
device it is the next refresh, and a device that stays without a connection keeps showing it. After seven
days without an answer from the site nothing can be read.

A page read to be kept carries `X-Openpne-Keep`. It marks no notification read and fetches no link card. It
neither writes the session nor sets a cookie: many such requests at once would write over what the member
does, and a cookie of the session as it was before they confirmed their password would sign them out.

## What stays on the device

| When | What was kept to read | Unsent messages, comments begun |
|---|---|---|
| The member signs out, with a connection or without | gone | gone |
| The site ended the login | gone at the next page | stay, and messages go once they sign in again |
| The member deletes their account | gone | gone |
| Another member signs in | gone | gone |
| The member opens a page in the Classic look | gone | stay |
| The member or the site turns it off | gone | gone |

Every page names the member it was made for in `X-Openpne-Member` (`0` for nobody), on both looks, and the
worker compares it with whose pages it keeps. So this does not rest on a script that only one look has.

Emptying may meet a refresh under way. What the site answered to a question asked before the device was
emptied is not written after it (`keep` and `emptied` in the worker). Anything new that writes there after
waiting for the site goes through `keep`.

It is not encrypted: whoever can open the browser can read it, as they could the site itself while the
member is signed in. The setting says so.

## Sent once

A message made here carries a `send_key`, and the site writes one key once
([group-talk.md](group-talk.md#sent-once)). The keys are remembered for longer than a device keeps an
unsent message (30 days).

The request also names its author. When the device has another member's session by then, the answer is
409 and nothing is written.

## Order and time

Messages are sent one at a time, in the order they were written, over all tabs (a Web Lock). One that is
refused stands aside with the reason and does not hold up the rest.

A message takes its place in the talk by when it **arrived**. Polls read forward from a cursor, and one
put into the past would not be seen by anyone who has the talk open. When it waited five minutes or more,
`written_at` tells when it was written, and the talk shows it. The device tells an age, not a time, as its
clock may be wrong.

An open talk is kept as it is shown, but its page is not told of a message deleted meanwhile. So a refresh
remembers which messages the site no longer sent (`gone`), and those do not come back.

One that has waited for a day is not sent before its author says so.

Polls are not kept waiting: they are made only with a connection.

## Sending without a page

Chromium can wake the worker when the connection is back (Background Sync). Safari and Firefox cannot: a
message waits until a page of the site is opened, and the talk says which of the two holds.
