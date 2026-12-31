# Group to-dos

What the members of a group have to do together, on lists: `/groups/{group}/todo`, and `/todo` for the lists of all of a member's
groups with what they have to do themselves ([`app/Features/GroupTodo`](../../app/Features/GroupTodo)). OpenPNE 3 had no such thing, so it is Modern alone: Classic
links to neither, and is sent from the first to the group's page.

It is a unit of its own, `groupTodo`, inside `group` ([feature-modules.md](feature-modules.md)). Switched off, nothing is deleted.

## For the members alone, and any of them may change it

Only members of the group see its to-dos, **also where the group lets everyone read**
([`GroupTodoAccess`](../../app/Features/GroupTodo/GroupTodoAccess.php)): they say who has promised what. `topic_post_authority` does not
apply, as it does not to talk.

Every member may add, change, tick and delete any to-do and any list, whoever made it. A to-do is not a post of its author's: who sees
that the hall is booked ticks it. It names who added it and who did it. When either withdraws, it stays with the group.

A to-do that is not the reader's to use is answered as one that is not there, before any field is looked at.

## Lists

A group has as many lists as it makes, up to 50, and up to 500 open to-dos in all, since a page shows every open one
([`TodoRules`](../../app/Features/GroupTodo/TodoRules.php)). Of what is done it shows the latest 50 of each list, with the count.

A **plain** list, for shopping and the like, has lines to tick and neither people nor days. It hides them and does not erase them: a list
made plain by mistake, or a to-do moved there and back, has them again.

### One at a time

A page shows one list, with the others a press away ([`board.tsx`](../../resources/js/pages/group/todo/board.tsx)): one that is used every
day, as for shopping, must not stand below the rest. `/todo` and the group's page are the same screen. The first has the lists of every group and,
under "Your to-dos", what is in the member's charge anywhere with their own; a list can be added to, ticked and made from there too.

Every list has an address of its own, `/todo/lists/{list}` or `/groups/{group}/todo/lists/{list}`, and `/todo/own` is what the member has to do. `/todo` and `/groups/{group}/todo` lead to one of them,
and the page then takes that one's address: a page that did not name its list would open another one at the next tick, once a second tab or another member had changed which comes first. They are paths and not
queries because Inertia then drops the late answer to a tick once another list has been opened.

`?todo=` asks for the list that a to-do is on, for the links of a talk message and of a notice, which do not know it. Without it the short addresses
open the last list that this browser had open, kept in a cookie. A list out of the reader's reach, or gone, is passed over.

### In an order of their own

A group's lists, the to-dos on a list and a member's own are put in order by hand, and **everyone in the group sees the same order**, as with stars.
`position` holds it, and 0 is one that nobody has placed. A new to-do stands above the placed ones, the newest first, under the field it was written in; a new list goes to the end.
Several that are sent at once stand as they were sent, so they are written from the last to the first.

- The starred and, but for a plain list, those with a day still come first, so a to-do moves only among those it stands with. The screen does not let it go further.
- One that is taken back to be done again has its old place: the order of a shopping list may be that of the shop.
- An order names every one that was on the screen, which are put round among the places they had. What it does not name, done or added meanwhile, keeps its place among them, and what is no longer there is passed over ([`PutTodosInOrder`](../../app/Features/GroupTodo/Actions/PutTodosInOrder.php)). Of two orders at once the later stands.
- An arrow key held down makes many orders: the screen sends the first at once and then only the latest, at most one in a second and a half.

### Written quickly

- On a slow connection the next line can be written while the last is being saved; they are saved one after another.
- Several lines pasted into the field are a to-do each, sent as an import is.
- On a plain list, what was done before is offered under the field and is put back by a press. A title that is there already is said, and not refused.

## In charge

One member or nobody, picked on the row or in the form. The first member to take what nobody has gets it, and a later one is told so. A leaver is taken off what is still to be
done, in the transaction that takes their seat ([`SeatRemoval`](../../app/Features/Group/SeatRemoval.php)). What puts somebody in charge
holds the group's row first, so nobody is put in charge of something in a group they are just leaving.

Whoever is put in charge by another member is notified on the site and by push, with no mail
([`PutInChargeNotification`](../../app/Notifications/GroupTodo/PutInChargeNotification.php)): one row for all that one save or import gave them.
A member can turn it off. What was done, deleted or given on before it is sent is not told. On Classic it opens the member's own page, as the group's is Modern alone. Opening the group's to-dos, or one's own page where it is listed, marks it read.
Nobody else is notified, of anything.

## A star

A to-do that comes before the others can be given a star, on any list and on a member's own. It is the
to-do's and not the reader's: **every member of the group sees the same stars**, and any may give or take one, as they may change anything else.
It says to the group what comes first, which a mark for oneself would not. Nobody is notified of it, and who gave it is not kept.

The starred stand above the rest wherever to-dos are listed, also above what is late, and by day among themselves. Pressed, the row
goes to its new place at once, unlike a tick.

## Two at once

- A tick says the state it wants and does not turn it round, so two members ticking at once do not undo each other. The first is who did it. A star is said the same way.
- The forms, of a to-do and of a list, send the fields that were changed, and do not write back what another member has changed since they were opened. Of the same
  field the later save stands.
- Deleting what is already gone succeeds. Editing or ticking it says that it has been deleted.

## A day is a day

`todos.due_date` names a day on the site's clock and is no instant ([runtime.md](runtime.md#site-timezone)). The browser compares it with the site's day.
A line such as "1/9まで 会場の予約" or "by 1/9 Book the hall" is read in the browser
([`read-todo.ts`](../../resources/js/pages/group/todo/read-todo.ts)), and the day is said before it is sent. What it cannot read stays in the title.

## What was just done stays in place

Ticked, a row stays where it was until the page is opened again, so that a slip is taken back with a second press. The pages that show open
to-dos alone are sent what was done within twelve hours for it, and leave out what was done before they were opened.
The presses on a row are asynchronous visits, so `use-todo.ts` loads the page anew itself when the site has been updated.

## What others change meanwhile

Two members in a shop tick the same list. An open page in view asks `/todo/mark` every 10 seconds, and once a minute when nobody has touched it for five, for a digest of what it shows
(`ReadTodos::mark()`), and reads itself again only when that has changed: reading a page takes up what is flashed for the next one
([sessions.md](sessions.md)), and costs more. What is added to the page must be in the digest too. A read under way when something is pressed is dropped, or it would take the press back on the screen.
A form stays that of the list it was opened for, also when somebody deletes that list and the page goes to another: saving it then says so. While something is being written for a list that is gone, the page stays.

## From a talk message

Most of what has to be done is said in talk, so a message can be made into a to-do from its bar or its sheet. Under a message that names
one day still ahead which something must be done by ("1/9までに", "by 1/9"), this is offered on a button
([`from-message.ts`](../../resources/js/pages/group/todo/from-message.ts)), in place of the calendar's
([group-calendar.md](group-calendar.md#from-a-talk-message)). "1/5まで" alone is not: it says as often how long something lasts. Where one
line says what to do, the name is filled in from it for the member to change; another day in it, as of the party to be answered for, stays there.

**A message makes one to-do** (`group_message_id`, unique), under talk's write lock, so two members pressing at once make one and both see
it ([`AddMessageToTodos`](../../app/Features/GroupTodo/Actions/AddMessageToTodos.php)). It goes on the list picked, or on the first that is not plain; a group with none is given one.

The message then names the to-do, and open screens hear of it as of an edit ([group-talk.md](group-talk.md#the-version-is-the-second-watermark)).
**Only members see that**, though others may read the talk. A later tick, change or deletion shows there on the next load. The to-do leads back to the message, and stays when that is deleted.

## From another app

"Bring from another app" takes pasted lines, or the table an app exports as CSV, and puts them on one list
([`read-import.ts`](../../resources/js/pages/group/todo/read-import.ts), `ImportTodos`). **No app is read by its name**, since each would have to be
followed as its format changes. A table is known by the words over its columns, in English and Japanese, and the member can choose other
columns. Headings that say nothing known may be the first to-do, which the member says. The browser reads it and shows what will be added; only that is sent, all of it or nothing.

- What cannot be read as one day, such as "every Monday", goes into the note. So does a title longer than 200 characters.
- What is done is left out unless asked for. The names of who was in charge are not read: they are nobody's on this site.
- JSON, spreadsheets' own files and ZIPs are refused. What an app shows can be copied and pasted instead.

## A member's own

A to-do may be one member's own and no group's: `owner_id` says whose, and `todo_list_id` is null. It stands on `/todo`, and **nobody else
sees it**. It cannot be given to a group or to another member, and it goes when its member withdraws. An AI account keeps none: nobody opens its page.
It hangs on the unit, so a site without groups has none.

## What an AI client reaches

Reading, adding, changing, ticking and deleting to-dos, a member's own too ([mcp.md](mcp.md#the-to-dos)). A list is renamed and deleted, and an order is put, on the screen alone;
what an AI adds stands in the order it was sent.
