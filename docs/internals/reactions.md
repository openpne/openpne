# Reactions

An emoji, or a word or picture of the site's own, that a member puts on a piece of content, in the one `reactions` table
([`app/Features/Reactions`](../../app/Features/Reactions)). Each surface owns its screens, its
routes and its authorization, and shares everything below. A reaction moves no read position or
unread count of the content it is on; it notifies the content's author through one row per content ([notifications.md](notifications.md#reaction-rows)).

## One table, no foreign key to the content

`reactable_id` carries **no** foreign key (a polymorphic column cannot), which is why nothing
cascades a reaction away with the content it is on, and every surface has to sweep by hand (below).

**One member may hold several emoji on one piece of content**: the unique key is `(reactable_type,
reactable_id, member_id, emoji)`. Narrowing it to one emoji per member later would have to throw rows
away, which is why the wide key is a decision rather than the shape that fell out. `emoji` compares
code points on both engines ([stored text](text-comparison.md#stored-text)), so `U+2764` and
`U+2764 U+FE0F` are two reactions on each.

## The vocabulary

What a site's members may add is the enabled rows of `site_reactions`, in `sort_order`, which
administrators set under Reaction settings. The migration writes the eight emoji every site begins
with, and a later one that the software should bring comes by a migration too. A row is an emoji, a word on
one of the colors of [`ReactionColor`](../../app/Features/Reactions/ReactionColor.php), or a picture.

- **`reactions.emoji` holds a token**: the emoji itself, or `site:{id}` for a word or a picture, so
  renaming one or replacing its picture changes it wherever it was given.
- **A chip carries its own `face`** when it is not an emoji, since a page left open, or a poll, may
  bring one that the page's vocabulary does not have. A chip drawn ahead of the server's answer takes it
  from the vocabulary.
- **Switched off is a state.** What was given stays and can be taken back but not added; a press on a
  chip the viewer does not hold opens the list of who reacted (Modern), or the chip is no button
  (Classic). With every row switched off no page offers a way to add one.
- **Deleting a word or a picture takes away what was given**
  ([`DeleteSiteReaction`](../../app/Features/Reactions/Actions/DeleteSiteReaction.php)). It is
  switched off first, and the row goes after what was given, so a deletion that breaks off can be asked
  for again; `AddReaction` refuses a token whose row is gone, and a second sweep takes what came before
  that. Deleting its file, as the Files list can, goes the same way through the file's observer. An open
  talk room draws the chip until it is reloaded. An emoji's row cannot be
  deleted: `DeleteSiteReaction` does nothing with one, without an error.
- **A picture is a public File**, since a web-public diary shows its chips to guests, and is drawn from
  its 120-pixel variant, which is still for an animated upload.

[`ReactionVocabulary`](../../app/Features/Reactions/ReactionVocabulary.php) is read by the add rule
and shipped to every page's picker as the `reactionVocabulary` prop. A prop is fixed at render time,
so a tab left open across a deploy goes on offering what it was rendered with; the server closes
that skew, as the add rule refuses a retired emoji with a 422 and the client's optimistic chip
reverts.

While the `reactions` feature unit is off
([feature-toggles.md](feature-toggles.md#enforcement)), pages are handed an empty vocabulary
(`offered()`) and `ReactionAggregates` answers no chips, so neither surface draws a reaction or a way
to add one; the add rule and the MCP tool schema keep `all()`, behind their closed gates. Talk's
version is handed out all the same, since a late link card is reported through it too
([group-talk.md](group-talk.md#the-version-is-the-second-watermark)).

## The effect of a press

Each row names an effect ([`effects.ts`](../../resources/js/lib/reactions/effects.ts)), and only the
member who presses sees it. The press leaves its intent and the chip it lights plays it, since the picker
that was pressed is gone by then; a chip lit by a poll plays nothing. Under `prefers-reduced-motion` nothing
plays, and the admin preview says so. Classic asks for the effect with a
`reaction-effect:play` event, answered by `reaction-effects-classic.ts`.

## One write path, one lock per surface

Add and remove are two URLs rather than one toggle: a tap that is retried, doubled, or racing a poll
has to settle where the member pointed. Both are idempotent at the row level, and both answer with
the content's **whole** chip row, so a reaction someone else added in the meantime arrives in the
same response.

A gate is answered before the write it guards runs, and nothing at the engine level would refuse a
reaction onto content deleted in between; what it left would be a row nothing ever collects. So
[`AddReaction`](../../app/Features/Reactions/Actions/AddReaction.php) and
[`RemoveReaction`](../../app/Features/Reactions/Actions/RemoveReaction.php) take the surface's locks
inside their transaction through its [`ReactionSurface`](../../app/Features/Reactions/ReactionSurface.php),
and a content found gone (`ReactionRefused`) becomes the surface's usual 404.

The order is **member → container → content**: the reactor's own member row, shared
([`ReactorLock`](../../app/Features/Reactions/ReactorLock.php)), then the surface's container row,
then the content re-read under it. Each surface's lock class names its container
([`TalkWriteLock`](../../app/Features/GroupTalk/TalkWriteLock.php),
[`TimelineThreadLock`](../../app/Features/Timeline/TimelineThreadLock.php),
[`DiaryThreadLock`](../../app/Features/Diary/DiaryThreadLock.php),
[`BoardLock`](../../app/Features/Group/BoardLock.php)). A surface's own delete and teardown keep to
the same order before they sweep (a withdrawal takes its author's member row first, a delete only
the container), which is what keeps the paths from deadlocking as well as from racing. The member
cascade (which locks the rows it deletes and sweeps nothing) and the OpenPNE 3 transfer write outside
that order. The transfer may carry a row by a
member who no longer holds the surface's write permission; where that permission is narrower than
reading (talk, the boards), they can then see the row but not remove it.

The MySQL-only lock-order tests (`*ReactionLockOrderTest`) hold a row from a second connection and
pin which locking read the write waits on.

## Reading

The chip row is counted in SQL and never hydrated
([`ReactionAggregates`](../../app/Features/Reactions/Queries/ReactionAggregates.php)): one grouped
read serves a whole page, and a write answers from the same query. Chips are **passed** into a
serializer, never read off the model, so a page cannot cost a query per row by accident.

Who reacted is the part that grows with the audience, so the names come from `GET .../reactions`
when a dialog is opened or a chip's tip has stayed open a moment. That read
([`Reactors`](../../app/Features/Reactions/Queries/Reactors.php)) carries an exact count and a capped
list of names, the viewer's friends first so the cap keeps them; past the cap the dialog has the
number and no more, since the list is read by a person. The one read with the page is a Classic
row's line of up to five friends who reacted, the latest first
([`FriendReactors`](../../app/Features/Reactions/Queries/FriendReactors.php)), one grouped query per
content type over the same rows as the chips. An AI account gets no such line, nor does anyone while the
friend unit is off; `Reactors` then puts nobody first. The names are offered only to a reader the reactor route admits.

## The row

A list row and a detail item draw their chips differently
([`components/reactions/reaction-bar.tsx`](../../resources/js/components/reactions/reaction-bar.tsx)).
What can be done about a row is reached by pointer: where a cursor can point, a bar floats over the
row ([`components/row/reveal-bar.tsx`](../../resources/js/components/row/reveal-bar.tsx)); where the
primary pointer is a finger, a long press raises the row's sheet
([`components/row/row-sheet.tsx`](../../resources/js/components/row/row-sheet.tsx)). A detail item's
actions sit behind a kebab ([`components/row/row-menu.tsx`](../../resources/js/components/row/row-menu.tsx)).

The sheet has the reactions, a block of what is done with the words, a block of what a talk message is made into, and
a last line for the row itself: editing it, who reacted, deleting it. A tile has room for a word or two, and its
accessible name is the whole phrase. A new action goes into the block it belongs to
([group-talk.md](group-talk.md#the-rows-actions) says how for talk). The bar has a few reactions, the button for the
others and the reply; talk, which has more to offer, keeps the rest by name in the same kebab at the bar's end.

The sheet rises over the lower part of the screen, where the pressed row may well be, so it names
the row it acts on and the pressed row is tinted while it is open; the page above it is dimmed
lightly and not blurred, unlike the header's menu sheet, so a row left in view is also found by
where it sits. Select text caps the body at 40vh so the copy item under it stays on the screen; a
unit test cannot see that height, so no test pins it.

Where a cursor can point, the bar is revealed by `:hover` and `:focus-visible` (and held out while
a control of its own is expanded), never `:focus-within`, since a click leaves
focus on what was clicked and would keep the bar out over a row nobody is on. Nor does the focus a menu gives
back after a press ([`lib/by-pointer.ts`](../../resources/js/lib/by-pointer.ts)). It covers the end of the
row's first line, so a link there, or a control marked `data-under-bar`, keeps it away while the
keyboard stands on that and no pointer is on the row; the next Tab into the bar brings it. The bar is a
toolbar of one Tab stop, with the arrow keys inside it, and the few emoji at its head are for a mouse alone:
the button after them offers the same, and a screen reader would read them out on every row. Where there is no
cursor its controls are `sr-only` rather than hidden: a screen reader on a touch screen cannot hold
a press, and these buttons are that reader's only way to what the sheet offers. `pointer-events` is
what keeps an invisible control from answering a finger on a hybrid machine; nothing in the coarse
lane writes it, so a touch screen reader's activation path is untouched. The trailing
`pointer-coarse:focus-within:absolute` re-floats the bar when a hardware keyboard tabs into the
coarse lane, where `not-sr-only`'s `position: static` would otherwise drop it into the flow.

## Classic

A Classic screen draws the chips with
[`x-classic.reactions`](../../resources/views/components/classic/reactions.blade.php), for a signed-in
member only, against the same routes as Modern. Those routes answer JSON unless the request asks for
a page by name ([`ReactionResponse`](../../app/Features/Reactions/ReactionResponse.php)): a caller that
sends no `Accept` header has always had JSON, so the missing header cannot be what selects the page.

- A write carrying `respond=page`, and not asking for JSON, is redirected after the gate and the
  write: to the Referer when [`SameOriginReferer`](../../app/Support/SameOriginReferer.php) takes
  it, otherwise to the content's own screen, with the box's id as
  the fragment. An invalid one goes to the same place having written nothing. A comment on a later
  page of a paginated thread is not on the screen the fallback lands on.
- The list of who reacted has no Classic fragment: the script draws it from the JSON index Modern
  reads. Only the friends' line is drawn with the page.
- The options to add are drawn once a request and filled in for each box
  ([`ClassicPicker`](../../app/Features/Reactions/ClassicPicker.php)): a page has a box for every post
  and reply, and each offers the whole vocabulary.
- The form adds, and a button for an emoji the viewer holds carries a `formaction` that removes. An option
  of the picker says nothing it need not (no `formaction` that adds, no `type`, no effect of `none`): with 20
  reactions of the site's own, the pickers are half of a timeline page's HTML. A button without the attribute reports the
  page's own URL as its `formAction`, so the script asks for the attribute first.

## Reclaiming the rows

Four paths take reactions away, and only the last is a cascade:

- the content's own delete, sweeping under the surface's lock in the same transaction;
- the container's teardown (a group's purge, a member's withdrawal for the posts, replies, diaries
  and those diaries' comments that go with the member row), likewise under the lock;
- the deletion of the site's own word or picture (above), which takes no surface's lock;
- the reacting member's withdrawal (`member_id` is a real foreign key).
