# Stickers

A message or a comment sent as one picture ([`app/Features/Stickers`](../../app/Features/Stickers)), in a talk, a
direct message, the comments of a diary, a topic or an event, or a reply on the timeline: short **words** in a look, which nobody
prepares or stores, or a **picture** that the site or a group registered ([below](#pictures)). Only
Modern sends them. The sections before Pictures are about words.

## The words are the body

`sticker` on the message or the comment holds the
[`StickerLook`](../../app/Features/Stickers/StickerLook.php), null for ordinary words. `timeline_posts` has the
column for its replies; a post that starts a thread is never a sticker. The words stay
in `body`, so search, excerpts, replies, notifications, mails and Classic need nothing of their own:
they show the words. The MCP tools add only that it was a sticker ([mcp.md](mcp.md#polls-and-stickers)).

A look's value is stored, so a case is neither renamed nor removed. A look the screen does not know is
drawn as its words.

## Sending never fails for the look

[`WordSticker::lookFor()`](../../app/Features/Stickers/WordSticker.php) decides what is stored, and
answers null, ordinary words, when the unit is off, the site no longer offers the look, the words are
longer than `MAX_LENGTH` or on two lines, or a file or a poll rides along. It is no validation rule: a tab opened
before an administrator changed the settings still gets its words through.

An edit of a [talk message](group-talk.md#editing-a-message) or a [timeline reply](timeline.md#editing) keeps the look while the new words fit a sticker, and
drops it for good once they do not.

## What the composer offers

The page is handed `WordSticker::offered()` as `stickers`, null while the `stickers` unit is off
([feature-toggles.md](feature-toggles.md)). The words and the looks are the site's, set on
[`StickerSettings`](../../app/Admin/Settings/Screens/StickerSettings.php).

**The standard words have no row.** Saved as they stand, or emptied, they are stored as `''` and read
in each member's language. They were chosen from the words most used on Japanese messengers, casual but
not blunt (了解です, not 了解！), and short, since a long phrase does not read as a sticker.

The looks show whichever was touched last, an offered word or the field, when the field's words fit.
One press sends. Words from the field leave it as any send does; an offered word leaves the draft, its
mentions and the picked files where they are.

## Under a comment form

[`useCommentStickers`](../../resources/js/lib/stickers/use-comment-stickers.ts) sends one press as a comment of
its own, to the address the form itself posts to. On an event it leaves the member's participation as it is.
The panel opens under the form's row of tools. Who may not comment is handed `null` for `stickers`.

A draft in the field stays also when the site was updated since the page was opened: the answer to a sticker comes
as a refused form's does, and the next visit loads the new version (`HandleInertiaRequests::onVersionChange()`).

On the server a request takes the field with
[`SendsSticker`](../../app/Http/Requests/Concerns/SendsSticker.php), and the action that writes the row stores it
with [`SentSticker`](../../app/Features/Stickers/SentSticker.php), which also gives the row's `sticker` and
`stickerPicture` to every page that draws one.

## Pictures

A row of `stickers` is a picture and its name. With no `group_id` it is the site's, registered in the admin
panel (Picture sticker settings) and offered wherever stickers are. With one it is that
group's, registered by whoever may edit the group on `/groups/{id}/stickers`, up to
`PictureSticker::MAX_PER_GROUP`, and offered in its talk and under its topics and events.

- **The name is the body**, written by the server from the row, and `sticker_id` beside it points at
  the row. So everything that reads words needs nothing of its own here either. The sender cannot edit it.
- **A picture that cannot be used is refused**, unlike a look: the sender never typed the name, so sending
  it as words would say something they did not. In a group `PictureSticker::picked()` is asked after the gate
  on writing, so a refusal tells an outsider nothing of a group's pictures. The insert asks again with `PictureSticker::hold()`, for
  one deleted in between.
- **Switched off is a state.** It is offered no more, and what was sent keeps its picture.
- **Deleted, by its row or by its file, what was sent stays as its name.** The foreign key lets go of
  what was sent, which is ordinary words from then on, its sender's to edit where words can be edited. An open screen shows the name once the picture fails to load.
- **Who may fetch the file** is `FilePolicy`'s: the site's anyone, since a diary open to the web shows its
  comments to guests; a group's whoever may read the group.
- **The composer names it `picture:{id}`** in the field that carries a look, and always shows it still. In
  a row it moves on the [terms of the hero](images.md#which-placements-animate).
- **Classic shows the picture too**, wherever the body stands whole; an excerpt gives the name.

## Drawing words

[`Sticker`](../../resources/js/components/stickers/sticker.tsx) is an inline SVG in the fonts of the
reader's device, so it looks a little different from one device to the next.
[`stickerLines`](../../resources/js/lib/stickers/layout.ts) breaks longer words in two between words.
