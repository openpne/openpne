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
off, the entries stand alone. An event the reader takes part in or waits for is marked, here and in the lists of events
([`OwnEventParts`](../../app/Features/GroupEvent/OwnEventParts.php)); an entry has no roster, so it never is.

## A member's own

An entry may be one member's own and no group's: `owner_id` says whose, and `group_id` is null. It stands on `/calendar` beside
the entries and events of the groups, so that a member sees what falls on the same day, and **nobody else sees it**: another member is answered as if it
were not there. The group's own calendar leaves it out for its member too, who would otherwise take it for something the others see.
It has no wider setting: what others should know goes into a group's calendar. A member of no group has a calendar all the same.

It is written at `/calendar` ([`OwnCalendarController`](../../app/Features/GroupCalendar/OwnCalendarController.php)) through the same Actions as a group's, so repeats and single days work alike
(`GroupCalendarAccess::canChangeEntry()`). It cannot be moved between the member and a group, and it goes when the member withdraws. An AI account keeps none: nobody opens its calendar.
It hangs on the calendar unit, so a site without groups has none.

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

The name of the month opens the grid of months, from the year of the first thing planned to the end of next year. What comes back every
year does not count as first: a birthday is often written down for the day of birth. No month says how much it holds, since what repeats fills them all.

An entry just added, or moved by an edit, is shown: its day is opened, and where the weeks shown do not reach it the page
turns to its month, unless the member has gone on to another day or line meanwhile. A repeat is followed only to its nearest day shown. A press on a day scrolls the day's list into view, as it stands under the table.
On the calendar of every group the member picks where an entry goes, a group or their own, with none chosen beforehand: a family's plan would
otherwise go to a club unseen, or stay with the member who thinks it shared. A link beside the line begins an event on the open day (`?open_date=` of its form), for a plan that needs people to sign up.

An entry of any week is found by the [search](search.md), which opens the calendar on its day.

## The line

"1/20 16:00 Meeting" typed in one line becomes an entry
([`read-line.ts`](../../resources/js/pages/group/calendar/read-line.ts)). It is read in the browser, by rules and
with no outside service, and what was read is shown before it is sent. The server takes only the fields. Without
a day in it, the line goes to the day that is open. An end before its start (22:00-6:00) is of the next day.

**It would rather read too little than wrongly.** What it does not know stays in the title, where the member sees
it. Japanese dates and times are read in the forms people write in chat, and numbers such as `1/20` always as month and
day. "毎週水曜" and its like are read as a repeat; a rhythm of two days ("毎週火曜・木曜") is left in the title, as one entry
cannot stand for both, and so is one with a date beside it ("1/13から毎週水曜").

## Colors

An entry is drawn in the color of its group, the one its header has without a picture (`derivedIdentityColor()`), and a
member's own in gray. Whoever writes it may pick one of eight instead ([`EntryColor`](../../app/Features/GroupCalendar/EntryColor.php)):
a family tells its people apart by it, a club its practices from its meetings. `color` is null until then, and picking the
group's own puts it back to null, so that the entry goes on following the group. An event always has the color of its group.

What lasts whole days is filled, with white text on it; what has its hour in one day is pale. A member's own has a lock in the table too. In the lists a dot before the
title carries the color. **The color says nothing that is not written too**: two groups may have the same one, so on the calendar of every group a row names its group.

## The form

It opens on the name and the days, with "All day" ticked: unticked, it is an hour from the next full one on. The end goes along when the start is
moved. The repeats, a place, a
note and a color are each a button until wanted, and those an entry has are open when it is edited. Taking one off the form empties it.

## Repeats

An entry may come back every week or other week, every month by its date or its weekday, or every year
([`Repeat`](../../app/Features/GroupCalendar/Repeat.php)). Its days are those of the first time, and the rhythm is read off
them, so a third Wednesday needs no field of its own. The 31st falls on the last day of a shorter month, and Feb 29 on
Feb 28. One time has to be over before the next begins. It is one row: the server works out the days for the weeks shown
(`GroupCalendarEntry::daysWithin()`), and an entry reaches the page once, with the list of `days` it begins on.

**A single day can be taken out or changed.** `skipped_days` holds the days it leaves out. A practice that moves for once is
a day skipped and an entry of its own in its place, made in one go ([`ChangeCalendarDay`](../../app/Features/GroupCalendar/Actions/ChangeCalendarDay.php)); nothing ties the two
together afterwards, which the form says. A day already taken out is refused, or a second press would put it there twice. Any other change is made to all its days, the past ones too, which the form says; to go on otherwise
from some day, the old one is given an end (`repeats_until`) and a new one is begun. Where the first day or
the rhythm changes, a skipped day stays out as long as the entry still comes to it, for another may stand in its place. With its last day skipped the entry is deleted, and an end that would leave it no day is refused. The table shows at most 500 repeating entries beside the
500 others.

## From a talk message

Dates are agreed on in talk, so a message can be put in the calendar from its bar or its sheet. Under a message that
names one day after today, together with a time or its month, the day is offered on a button
([`from-message.ts`](../../resources/js/pages/group/calendar/from-message.ts)); "tomorrow" alone is not, as it is in half of what
people say, nor is a message with two days or two times, or one that calls something off. The words are read in the reader's browser, as of the day they were written, and the member has the last word on the entry's name.

**A message makes one entry** (`group_message_id`, unique), under talk's write lock, so two members pressing at once
make one and both see it. The name is filled in where one noun stands apart after the day and time ("1/9 10時 歯医者"), and left empty for anything else. The message then says that it is in the calendar, and open screens hear of it as of an edit
([group-talk.md](group-talk.md#the-version-is-the-second-watermark)). The link opens the calendar on that day (`?day=`).
A later change or deletion of the entry shows there on the next load. An edit of the message does not move the entry, and the entry stays when the message is deleted.

## From an AI client

The MCP tools read and write the calendar as the member does ([mcp.md](mcp.md#the-group-calendar)).

## On the group's page

"Coming up" names the next three in 60 days, entries and events. Of the entries under way it names only the one that
ends first, or long ones would keep tomorrow off the list. One that repeats may stand there more than once. Below them
stand, up to three, the ones of the next 14 days that come once, or once a year, where the three did not reach them: a group with
something on every weekday would otherwise never see its one appointment. With nothing in those days it is there only for who may add an entry, as a way to the calendar. The list of
recent events stays beside it: that one is ordered by what was last written, which is where a talk about an event is found.
