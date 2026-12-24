# Boxes, notices and icons on the Modern surface

Some habits turn up in every interface nobody made a choice about, those drawn by an AI above all. None of
them is wrong by itself. Each is a mark that says nothing, so the marks that do say something are harder to
find. Before adding one, name the job it does on this screen; when there is none, leave it out.

- **One signal for a status.** A notice is a tint, a hairline border and, where the color alone would carry
  the meaning, an icon. No thick colored edge on one side:
  [`SideStripeGuardTest`](../../tests/Feature/Frontend/SideStripeGuardTest.php) fails on its usual spellings. The line beside a
  quotation (`.rich-body blockquote`) stays, as that is how a quotation is written.
- **One box deep.** Rows inside a card are divided by hairlines and run to its edges; they are not boxes of
  their own. A box inside a box is for a thing with an edge of its own: a poll, a link card, a file, a form
  field, an option to press.
- **Figures share a panel.** A set of numbers is one panel, not a card for each.
- **An icon once.** A section's heading may carry the icon of its kind; the rows under it, all of that kind,
  do not repeat it. In a mixed list the icon tells the kinds apart, and belongs on the row.
- **No decoration for its own sake**: gradients (the scrim under a name on a photo is not one, nor the cover drawn for a page without a picture), glows, text
  in a gradient, a tile behind an icon, emoji as icons, a line of text that repeats the heading.

The borders of form controls are dark for contrast (`contrast.test.ts`), not for weight: do not lighten them.

A test cannot see most of this. For a new screen, have the pictures alone judged by someone who did not make
it, a person or an AI that was not told how it came about, and ask what each box, line and icon is for.
