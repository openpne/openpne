# Typography: emphasis on the Modern surface

Font weight has two jobs and no others:

1. **Naming a region** — page titles, the top bar's label, group and card-band headings. Weight 600, through [`headingVariants`](../../resources/js/components/ui/heading.tsx).
2. **Marking unread state.** Weight 600.

Everything else is 400. A row's hierarchy comes from size and color instead: the line that identifies
the entry is the largest text in it, the context line above it is smaller, and metadata is smaller
still and muted. Weight is not a third axis on top of that — spend it on the two jobs and it keeps
meaning something.

## Why emphasis is binary

Latin glyphs render in Instrument Sans, which ships 400/500/600. Japanese never does: the `@font-face`
`unicode-range` covers Latin only, so CJK always falls back to the platform font — Hiragino Sans,
Noto Sans CJK, Yu Gothic — and which faces those ship varies by OS version. Put meaning on an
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

`bar` is not compared with the content ranks: the name is 16px at both widths, and the ranks from
`display` to `label` start below the bar's line, so a page title or a settings group drawn larger
than the name above it is not an inverted rank.

Six content ranks rather than three, because that is what the screens use: the notification settings
page runs page title over section over nested heading, and collapsing the middle rank would leave two
of them on the same size with only a rule between. Weight is 600 at every rank — it says "this names
a region" — and the rank is the size.

## What the rule does not cover

- **Authored content** — `<strong>` in anything rendered through `RichBody`, and the `.rich-body`
  rules in `app.css`. That covers member bodies as well as the admin-written login message, home
  notice and policy pages: the writer's emphasis, not the interface's.
- **Identity marks** — the files in `FontWeightGuardTest`'s `OUT_OF_SCOPE`. Site identity rather than
  text hierarchy.
- **The Classic surface and the admin panel.** Separate stacks.

## The guard

[`FontWeightGuardTest`](../../tests/Feature/Frontend/FontWeightGuardTest.php) fails a weight class
anywhere outside the heading recipe, the unread helper and the identity marks. When it does, there
are two honest answers — the text names a region or marks unread and belongs in the recipe that owns
that role, or it does not and the weight comes out. A component that genuinely needs to keep weight
earns it through the on-device comparison (label against value, current against not-current, primary
against secondary, in light and dark, including hover, focus and disabled) and is recorded with the
state it was judged in and the axis it failed.

Plain CSS and semantic `<strong>` are outside it by construction, so they stay a review question. The
budgets are counts, which cannot see a removal and an addition inside one owner file cancelling out.
Occurrence fingerprints would; move to those if that ever actually happens.
