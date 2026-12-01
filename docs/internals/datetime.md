# Date and time display

Which shape a date takes on screen, and why. The clock itself — `APP_TIMEZONE`, how it reaches the
client, how instants are stored — is [runtime.md](runtime.md).

Applies to the Modern surface and the admin panel, which have different readers and so different
shapes — see [Admin](#admin). Classic keeps OpenPNE 3's formats: its value to a migrating site is that
screens do not move under them.

## Rules

1. **Seconds never appear in a display.** They are in `dateTime` and in the hover title of an
   abbreviated shape; nothing a reader acts on needs them.
2. **The hour is always two digits** (`00:05`, not `0:05`). `H:mm` is CLDR's Japanese default and is
   not wrong, but padding makes a column of times line up, and it is what Classic already renders.
3. **A year the reader is already in is not shown.** The test is calendar-year equality on the site's
   clock, not "within twelve months" — on 2 January, last 31 December must still carry its year.
4. **One unit of meaning per stamp.** A list row shows what distinguishes it from its neighbours, not
   everything known about it.
5. **Machines get the whole value.** Every stamp renders as `<time dateTime="…">` carrying the
   offset-bearing ISO, whatever the visible text says.
6. **The weekday is shown where the reader is placing the day in their own week** — planning an event,
   or finding their way back through a conversation. Not on a list row, whose reader is only telling it
   from the rows around it.

Every boundary — "today", "this year" — is the site's, not the viewer's, so one row reads the same for
every reader wherever they are.

## Shapes

Which shape a stamp takes follows from what its reader is doing:

- **`absolute`** — the one thing a page is about (a diary entry, a topic, an event, a timeline post).
  It gets linked to and read out of context, so the year stays.
- **`listStamp`** — a row whose reader is placing it on a calendar: diary and topic lists, the message
  inbox, group activity.
- **`relative`** — a row whose reader is asking what is new: notifications, timeline posts and replies,
  comments.
- **`clockTime`** — a message in a conversation, whose day is named by the heading above it.
- **A civil date** is a calendar day with no instant behind it. Wherever an event's own dates appear
  they carry the weekday, so the same datum never shows in two shapes; the issue pages' event rows are
  the one exception, being lines in a week-ahead list rather than the event's own page, and take the
  month-day with its year by rule 3.

Instants and civil dates are different types with different components (`<Timestamp>`, `<CivilDate>`):
rendering a civil date as an instant shifts it a day for viewers west of the site. Every shape of an
instant but `absolute` carries the full value as a `title`; `absolute` already names the day and the
minute, and a title differing only in seconds is noise.

### A conversation

A conversation is the one place a date is split across two elements: the rows of a day sit under a
date heading — `今日`, `昨日`, then the day with its weekday — and each row carries `clockTime` alone.
That is rule 4 taken as far as it goes: the day is said once for the stretch it covers. The heading
carries the weekday by rule 6, which costs nothing per row, and its year follows rule 3; an event's
civil date carries its year wherever the event itself is shown, because planning crosses years.

`clockTime` rather than `listStamp`, whose today branch renders the same string: a list stamp's shape
depends on the clock, so a conversation left open across the site's midnight would see every row turn
from `00:05` into `8月12日`. A conversation's rows are placed by their heading and never change shape.

### How long ago

`relative` reads "just now", then minutes, hours and days, and past a week falls back to the `listStamp`
shape. Two things about that are deliberate:

- **Days are calendar days on the site's clock, not elapsed time divided by 24.** Saturday 11:00 read on
  Monday 10:00 is 47 hours; floor division calls that one day ago, but Saturday is two days before
  Monday. Hours below a day stay on elapsed time, so yesterday 23:00 read at 01:00 is still `2時間前`.
- **One unit, no "about".** `3日4時間前` and `約3時間前` both say less than `3日前` does.

A week is where it stops. Past that the reader is no longer placing the row against now, and a count of
days becomes work to decode rather than a shortcut.

The Classic timeline is the one exception, because it keeps what OpenPNE 3 showed: `jquery.timeago`'s
ladder and words, with no cap ([`classic-timeago.js`](../../public/js/classic-timeago.js)).

Neither an abbreviated nor a relative stamp withholds anything a reader needs, so the hover title,
which reaches neither the keyboard nor assistive technology, carries no contract: in a time-ordered
list the stamp's position already says what it leaves out, and `relative` only ever replaces a date
less than a week old.

## Re-reading the clock

A shape that depends on the clock re-reads it, on two timers with different shapes.

- **The site's day boundary is shared** (`use-site-day.ts`), since every stamp crosses it at the same
  instant. The next boundary is found by bisection rather than arithmetic, because neither shortcut
  survives a DST transition: counting the remaining wall-clock seconds out of 86400 lands an hour late
  on a 23-hour day, and converting the next local `00:00` to an instant fails where that wall time does
  not exist at all (in America/Santiago on 2026-09-06 the clock goes 23:59 → 01:00). What is always
  well defined is the first instant whose site date differs from now's, so that is what is bracketed
  and bisected.
- **A relative stamp's own boundary is per stamp** (`use-relative-refresh.ts`), because each one
  reaches its next minute or hour at its own moment. Only the one boundary ahead is armed, so a list
  fires each timer once rather than everything waking on a common tick; nothing past a day is armed,
  as the day clock has it.

What the component hands the hook is a deadline, not a delay: a delay measured after commit can
straddle a boundary the text has already crossed, and the timer then waits for the next one.

## Admin

| | Format |
|---|---|
| An instant | `2026-08-10 09:05` |
| A civil date | `2026-08-14` |

Sortable digits rather than the locale's narrative form, because the reader is different: an operator
scans and compares rows, and `2026-08-10 09:05` lines up in a column where `2026年8月10日` does not.
The two rules the member surface sets still hold — no seconds, and a civil date never grows a time.

**No relative time anywhere in admin.** "3 days ago" cannot be filtered by period or compared between
two rows, which is most of what an operator does with a timestamp.

The format is Filament's panel-wide default (`AdminPanelProvider::boot`), not an argument per column, so
a screen added later inherits it; a column passing its own is a test failure. Timezone needs no wiring —
Filament resolves it through `FilamentTimezone`, which falls back to `config('app.timezone')`, the same
site clock the member surfaces render in.
