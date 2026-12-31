# The look of Modern's screens

Rules for a new screen or a change to one. Most were chosen by comparing running screens. Weight has a
document of its own ([typography.md](typography.md)), and so do the frame ([modern-frame.md](modern-frame.md))
and what a notice looks like ([notices.md](notices.md)).

## Sections and cards

- **A card holds one kind of thing, and no card stands in a card.** The edges of two boxes a few pixels apart
  are harder to read than one. What would be an inner box is a row, with a line between it and the next
  (`List`, `ListRow`). The linter refuses a `Card`, `Panel` or `HomeSection` written inside another; a box made by
  hand is for the reviewer.
- **On a group's or a member's page a section's heading stands over its card**
  ([`HomeSection`](../../resources/js/components/sections/home-section.tsx)), and the picked day of the calendar
  is headed the same way.
- **A row of such a section begins with what tells it from the next**: a face where the person matters, the day where the day does
  ([`SectionRow`](../../resources/js/components/sections/section-row.tsx),
  [`DayTile`](../../resources/js/components/sections/day-tile.tsx)).
- **The way to add something is the last row of its list** (`AddRow`).

## Space and text

- On a phone the content begins 16px below the header.
- The body of a post has 24px a line.
- Things with one role look alike on every screen. Take the component that has the role; do not
  copy its classes.

## Color

- **Color never tells something alone.** A word, an icon or a shape says it too: when color took the place of the
  outline on a member's own calendar entries, a lock had to come with it.
- A header without a picture is a pale tint of the color of its group or member. The deep color is for small areas: a
  badge, an entry that fills its day.
- A group has the color its managers picked ([`IdentityColor`](../../app/Support/IdentityColor.php)): its header and its
  badge where they have no picture, and what it has on the calendar. With none picked, the name gives the
  color of the header and the calendar (`groupColor()`), and the badge is gray.
- White stands on the deep colors (`IDENTITY_COLORS`), and normal text on their tints. Text keeps 4.5:1, on what is
  drawn back too.
- What only a background fills vanishes in forced colors. Where the color is the content, as on a swatch, it is kept with
  `forced-color-adjust-none`.

## Before it is done

Look at it on a phone and a PC, light and dark, at 320px in English, with the text at 200%, and with little on it as
well as much. A list that comes to share a row's classes with another is looked at with one line, two and many.
