# Naming icon-only controls

A control that paints a glyph and no word has to say what it does twice: once to a screen reader, and
once to the person looking at it. [`Tip`](../../resources/js/components/ui/tooltip.tsx) is both, from
one argument.

The rule is per state, not per component: a control that is icon-only in one state and carries its
word in another takes a `Tip` in the wordless state alone. Where a word is already on screen, nothing
is added — a floated copy of what the reader can see, or an `aria-label` spelling something else over
it, both say something the visible label does not. The key that sends a form is no copy of
the word: `SubmitKeyTip` raises it beside the button, and `keys` adds it to a `Tip`.

`silent` is the exception that proves it. A control that collapses in place — the floating action
button, whose label animates its own width — cannot have the wrapper swapped in and out around it:
that changes the element type at that position, React rebuilds the pill, and the label jumps instead
of moving. So it stays wrapped in both states and the panel is what is held back.

## Why the label is one argument

`Tip` clones the child to set `aria-label`, rather than letting Radix's `Trigger asChild` merge it
down. Slot's merge lets the child's own props win, so a child that already carried an `aria-label`
would keep it, disagree with the panel beside it, and leave the tooltip, the screenshots and the
`getByRole('button', { name })` queries all green. Cloning makes the disagreement impossible; a child
that brought its own name throws in dev instead.

That guard sees the direct child's props and nothing deeper. An `aria-label` written inside a
component child is invisible to it — it catches a mistake, it does not prove there is none. The
injection is bounded the same way: wrap something that carries its props and ref to a DOM node. A
component child that drops them ends up with no name anywhere, and nothing throws for it.

## Why the panel is not a description

Radix associates the panel with its trigger through `aria-describedby`. Here the panel's text *is* the
name, so the association is dropped — kept, it reads out as "Reply, button, Reply". Radix's own answer
to the double announcement runs the other way: give `Content` an `aria-label` and let the visible text
stay a description. That is for a trigger named from somewhere else; it is not this case, so the
association goes rather than the text. The child's own `aria-describedby` is untouched — it may point
at an error or a hint that has nothing to do with the tooltip.

## Why focus alone does not raise it

Radix opens the panel on any focus it did not see a pointer press for, and focus moves on its own
more often than a keyboard moves it: a dialog focuses its close control as it opens and its trigger
as it shuts. After a tap that meant "Close" floating in the nav sheet and "Menu" floating once it was
gone. So a focus raises the panel only when the browser draws a ring for it — `:focus-visible`. A
focus a script moves inherits the modality of the last input, so a dialog's focus is visible after a
keypress and not after a tap — the keyboard's tooltip stays, the tap's goes.

## Where nothing can hover

On a device with no input that hovers (`any-hover: none` — a phone), `Tip` renders the named control
and no Radix tooltip around it. Nothing there could raise the panel except a keyboard attached to a
touch-only device, and a list of rows with several icon controls each paid for those tooltips on
every first render. The query is read when the control mounts, so a pointer attached later raises
panels only on controls mounted from then on.

## What is deliberately not covered

- **Touch.** No tooltip is raised by a finger, on any platform. This is why `label` lands on the
  element regardless: the control must be usable knowing only what it paints, and a long-press sheet
  is where a phone puts the words.
- **Disabled controls.** A `disabled` element takes no pointer events and no focus, so nothing is
  raised over one. Moving them to `aria-disabled` plus a click guard was considered and dropped: the
  behavior change is real and the reward is a control's own name, when what a disabled control needs
  said is *why it cannot be pressed* — a different feature.
- **`title=` for shortened text.** The native `title` on a truncated line or a shortened date gives
  the full form of what had to be cut. That is a different job from naming a control, and it stays.
  The people grid's face tile, which draws no name, carries its `aria-label` as a native `title` too.
- **Machine enforcement.** "Icon-only" is not decidable from source: a glyph, a truncating label and
  a word are all children. A lint on new `title=` would be decidable but would fire on the
  shortened-text case above. So this is a review question, and the dev throw covers the one part of
  it that is mechanical — two names on one control.

## The provider

The `TooltipProvider` sits at the root (app.tsx) rather than around each tooltip: per-tooltip
providers would each keep their own skip-delay timer, the shared state that makes the second of two
neighbouring icons open instantly.
