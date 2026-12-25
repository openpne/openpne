# Group calendar

What a group has planned, on the days it falls on: `/groups/{group}/calendar`, and `/calendar` for every
group the member is in ([`app/Features/GroupCalendar`](../../app/Features/GroupCalendar)). OpenPNE 3 had
no such thing, so it is Modern alone: Classic links to neither, and is sent from the first to the group's page.

## An entry is not an event

An event is something to take part in: it has a body, a place, comments and those who join, and posting one
notifies the group. An entry of the calendar is a line (`group_calendar_entries`): what, which day, and if wanted
a time, a place and a note. It notifies nobody and has no page.

**The calendar shows both.** An event is read from `group_events` and drawn beside the entries, never copied, so
an event moved to another day moves here. It opens its own page and is changed there. With the event unit
off, the entries stand alone.

## It belongs to the group

Who may read the events of a group reads its calendar, and who may post an event writes in it
([`GroupCalendarAccess`](../../app/Features/GroupCalendar/GroupCalendarAccess.php)). It has no setting of
its own, since a calendar that showed events to fewer or more people than the events do would be wrong.

**Whoever may add an entry may change and delete any**, unlike a post, which is its author's. When practice moves
to Thursday, whoever hears of it corrects the calendar. An entry names who added it and who changed it
last. When either withdraws, the entry stays with the group.

Two edits at once are not told apart: the later save stands. Deleting an entry that is already gone succeeds, as it
is what was asked for, and editing one says that someone has deleted it.

## Days and times are written, not instants

A day is a `CivilDate` and a time is the text `H:i`, as on an event ([datetime.md](datetime.md)). Practice at
19:00 is at 19:00 to every reader, whatever zone their device keeps. "Today" is the site's. No
start time is the whole day. An entry runs for at most a year (`GroupCalendarEntry::MAX_DAYS`), which lets the query
begin at a date in the index and not at the first row of the group.

## The weeks shown

The page opens on five weeks from this one ([`CalendarWindow`](../../app/Features/GroupCalendar/CalendarWindow.php)),
as a month's table is nearly all past days by its end. `?month=` turns to a whole month. At most 500 entries
and 500 events are read, and the page says when some are missing.

## The line

"1/20 16:00 Meeting" typed in one line becomes an entry
([`read-line.ts`](../../resources/js/pages/group/calendar/read-line.ts)). It is read in the browser, by rules and
with no outside service, and what was read is shown before it is sent. The server takes only the fields. Without
a day in it, the line goes to the day that is open. An end before its start (22:00-6:00) is of the next day.

**It would rather read too little than wrongly.** What it does not know stays in the title, where the member sees
it. Words for a repeat ("every Wednesday") are left there too, as reading only the Wednesday would quietly make
one entry out of many. Japanese dates and times are read in the forms people write in chat, and numbers such
as `1/20` always as month and day.
