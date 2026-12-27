# Notices and decoration on the Modern surface

Some habits turn up in every interface nobody made a choice about, those drawn by an AI above all. None of
them is wrong by itself. Each is a mark that says nothing, so the marks that do say something are harder to
find. Before adding one, name the job it does on this screen; when there is none, leave it out.

- **One signal for a status.** A notice is a tint, a hairline border and, where the color alone would carry
  the meaning, an icon. No thick colored edge on one side:
  [`SideStripeGuardTest`](../../tests/Feature/Frontend/SideStripeGuardTest.php) fails on its usual
  spellings. The line beside a quotation (`.rich-body blockquote`) stays, as that is how a quotation is
  written.
- **No decoration for its own sake**: gradients (the scrim under a name on a photo is not one, nor the cover
  drawn for a page without a picture), glows, text in a gradient, a tile behind an icon, emoji as icons, a
  line of text that repeats the heading.

Borders that show where a thing begins and ends do a job. The figures of the admin dashboard, and the rows of a
section on the group page, are boxes for that: without them the edges were hard to make out. The borders of form
controls are dark for contrast (`contrast.test.ts`), so do not lighten them either.

A test cannot see most of this. For a new screen, have the pictures alone judged by someone who did not make
it, a person or an AI that was not told how it came about, and ask what each box, line and icon is for.
