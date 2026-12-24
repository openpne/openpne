# Stickers

A message sent as one picture, in a talk or a direct message
([`app/Features/Stickers`](../../app/Features/Stickers)): short **words** in a look, which nobody
prepares or stores, or a **picture** that the site or a group registered ([below](#pictures)). Only
Modern sends them. The sections before Pictures are about words.

## The words are the body

`group_messages.sticker` and `direct_messages.sticker` hold the
[`StickerLook`](../../app/Features/Stickers/StickerLook.php), null for ordinary words. The words stay
in `body`, so search, excerpts, replies, notifications, mails and Classic need nothing of their own:
they show the words. The MCP tools add only that it was a sticker ([mcp.md](mcp.md#polls-and-stickers)).

A look's value is stored, so a case is neither renamed nor removed. A look the screen does not know is
drawn as its words.

## Sending never fails for the look

[`WordSticker::lookFor()`](../../app/Features/Stickers/WordSticker.php) decides what is stored, and
answers null, ordinary words, when the unit is off, the site no longer offers the look, the words are
longer than `MAX_LENGTH` or on two lines, or a file rides along. It is no validation rule: a tab opened
before an administrator changed the settings still gets its words through.

An [edit](group-talk.md#editing-a-message) keeps the look while the new words fit a sticker, and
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

## Pictures

A row of `stickers` is a picture and its name. With no `group_id` it is the site's, registered in the admin
panel (Picture sticker settings) and offered in every talk and direct message. With one it is that
group's, registered by whoever may edit the group on `/groups/{id}/stickers`, up to
`PictureSticker::MAX_PER_GROUP`, and offered in its talk alone.

- **The name is the body**, written by the server from the row, and `sticker_id` on the message points at
  the row. So everything that reads words needs nothing of its own here either. The sender cannot edit it.
- **A picture that cannot be used is refused**, unlike a look: the sender never typed the name, so sending
  it as words would say something they did not. In talk `PictureSticker::picked()` is asked after the gate
  on writing, so a refusal tells an outsider nothing of a group's pictures. The insert asks again with `PictureSticker::hold()`, for
  one deleted in between.
- **Switched off is a state.** It is offered no more, and what was sent keeps its picture.
- **Deleted, by its row or by its file, what was sent stays as its name.** The foreign key lets go of
  the messages, which are ordinary words from then on, their sender's to edit. An open screen shows the name once the picture fails to load.
- **Who may fetch the file** is `FilePolicy`'s: the site's any signed-in member, a group's whoever may read
  the group's talk.
- **The composer names it `picture:{id}`** in the field that carries a look, and always shows it still. In
  a row it moves on the [terms of the hero](images.md#which-placements-animate).
- **Classic shows the picture too**, in the talk and in the mailbox.

## Drawing words

[`Sticker`](../../resources/js/components/stickers/sticker.tsx) is an inline SVG in the fonts of the
reader's device, so it looks a little different from one device to the next.
[`stickerLines`](../../resources/js/lib/stickers/layout.ts) breaks longer words in two between words.
