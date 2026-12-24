# Stickers

Short words sent as a picture, in a talk or a direct message
([`app/Features/Stickers`](../../app/Features/Stickers)). Nobody prepares or stores a picture: the
message is ordinary words with a **look** beside them, and the Modern screen draws the two.

## The words are the body

`group_messages.sticker` and `direct_messages.sticker` hold the
[`StickerLook`](../../app/Features/Stickers/StickerLook.php), null for ordinary words. The words stay
in `body`, so search, excerpts, replies, notifications, mails, the MCP tools and Classic need nothing
of their own: they show the words.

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
[`StickerSettings`](../../app/Filament/Pages/StickerSettings.php).

**The standard words have no row.** Saved as they stand, or emptied, they are stored as `''` and read
in each member's language. They were chosen from the words most used on Japanese messengers, in a tone
between formal and casual, and short, since a long phrase does not read as a sticker.

The looks show whichever was touched last, an offered word or the field, when the field's words fit.
One press sends. Words from the field leave it as any send does; an offered word leaves the draft, its
mentions and the picked files where they are.

## Drawing

[`Sticker`](../../resources/js/components/stickers/sticker.tsx) is an inline SVG in the fonts of the
reader's device, so it looks a little different from one device to the next.
[`stickerLines`](../../resources/js/lib/stickers/layout.ts) breaks longer words in two between words.
