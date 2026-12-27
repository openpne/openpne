# Typography: emphasis on the Modern surface

How the screens look otherwise: [modern-look.md](modern-look.md).

Font weight has three jobs and no others:

1. **Naming a region** — page titles, the top bar's label, group and card-band headings. Weight 600, through [`headingVariants`](../../resources/js/components/ui/heading.tsx).
2. **Marking unread state.** Weight 600.
3. **Naming who speaks**: the name over a message, a comment, a reply or a post that stands in full.
   Weight 600 in the text color, through [`speakerName`](../../resources/js/components/speaker-name.ts).
   It tells where one voice ends and the next begins, which the link color did before. What stands in
   for a withdrawn member is no name and stays muted at 400. The name in a row of a list stays at 400
   as well, since the title leads there.

Everything else is 400. A row's hierarchy comes from size and color instead: the line that identifies
the entry is the largest text in it, the context line above it is smaller, and metadata is smaller
still and muted. Weight is not a third axis on top of that — spend it on these jobs and it keeps
meaning something.

## Why emphasis is binary

No font is shipped: all text renders in the reader's platform fonts. For Japanese those are Hiragino
Sans, Noto Sans CJK or Yu Gothic, and which faces they ship varies by OS version. Put meaning on an
in-between step and the meaning becomes device-dependent: where a family has only 400 and 700 faces,
CSS font matching resolves 500 down to 400 and 600 up to 700.

So the scale is 400 and 600, and 600 rather than 700: on a two-face family it resolves to the heavier
one, so the step is always visible, without the extra weight 700 carries where the full ramp exists.
This is a product decision about how many roles to define, not a claim that intermediate faces are
unavailable — on iOS 18 and Android 15 they are.

## Heading roles

`headingVariants` is exported as a recipe as well as a `Heading` component, because a heading is not
always an `h1`/`h2`/`h3`: the top bar's label is a `span`, a fieldset's is a `legend`. Those consume
the recipe; document headings use the component, which keeps the heading level independent of the
visual rank. A class passed to a `components/ui` component must be a static string
(`shadcn/require-static-classes`), so a dialog title takes the component through `asChild`.

The independence runs the other way too: an element can be a heading in the document without taking a
heading rank. A settings row's name is an `h3` — the page is worth navigating by heading — styled as
the row's content line, because that is what it is. A bare `h3` outside the recipe is that case, not
a missed migration.

`bar`, the name in the phone header and in the place bar, is not compared with the content ranks: the
name is 16px at both widths, and the ranks from `display` to `label` start below the bar's line, so a
page title or a settings group drawn larger than the name above it is not an inverted rank.

More content ranks than three, because that is what the screens use: the notification settings
page runs page title over section over nested heading, and collapsing the middle rank would leave two
of them on the same size with only a rule between. Weight is 600 at every rank — it says "this names
a region" — and the rank is the size.

## What the rule does not cover

- **Authored content** — `<strong>` in anything rendered through `RichBody`, and the `.rich-body`
  rules in `app.css`. That covers member bodies as well as the admin-written login message, home
  notice and policy pages: the writer's emphasis, not the interface's.
- **Identity marks** — the files in `FontWeightGuardTest`'s `OUT_OF_SCOPE`. Site identity rather than
  text hierarchy.
- **The Classic surface.** A separate stack. The admin panel's screens are held to these rules.

## The guard

[`FontWeightGuardTest`](../../tests/Feature/Frontend/FontWeightGuardTest.php) fails a weight class in
a `.ts`/`.tsx` file under `resources/js` that holds no budget, or a count off its budget. When it
does, there are two honest answers — the text names a region, marks unread or names a speaker and
belongs in the recipe that owns that role, or it does not and the weight comes out. A component that genuinely
needs to keep weight earns an `EARNED_EXCEPTIONS` entry through the on-device check, judged in light
and dark, including hover, focus and disabled.

Plain CSS and semantic `<strong>` are outside it by construction, so they stay a review question. The
budgets are per-file counts, which cannot see a removal and an addition inside one budgeted file
cancelling out. Occurrence fingerprints would; move to those if that ever actually happens.
