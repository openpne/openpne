# Polls

A question with 2 to 10 choices, attached to a post and drawn under its body, where a YouTube video is
([`app/Features/Polls`](../../app/Features/Polls)). It can be made in talk, an event, a topic, a diary, a
timeline post, and the comments and replies of these, not in a direct message.

## Whose poll it is

**A poll belongs to the one post it was made in, and has no rule of its own.** Who sees it is who may
read that post, and who votes is who may comment there, both asked of the post's own access class on
every request ([`PollHost`](../../app/Features/Polls/PollHost.php)). While timeline posting is switched off
replies stop, but its posts still take votes, as they take reactions. One post has at most one poll, and a
poll is never moved to another.

Its author, as long as they may still vote there, ends it, opens it again and deletes it; for a poll an AI account
made, so does the account's owner wherever they can see it, since the account has no screen. Whoever moderates
the place deletes the post, and the poll goes with it: `pollable` has no foreign key, so every deletion of a post calls
[`PollSweep`](../../app/Features/Polls/PollSweep.php) beside its sweep of the reactions.

**A post written with no words has the question for its body**, set before validation
([`PollRules`](../../app/Http/Requests/Concerns/PollRules.php); what a poll takes is [`PollInput`](../../app/Features/Polls/PollInput.php)), as plain text. Search, excerpts, notifications and mails
quote a body and so need no case for a poll. The poll does not repeat a question that is the body (`isAsked`).

What was asked is fixed once posted: neither the question, the choices nor whether names are shown can be
edited, since votes were given on them. A diary, a topic or an event without a poll can be given one by an edit.

## Its link draws it

`/polls/{id}` leads to the post, a comment's to the page of the thread it is on. Pasted in another body, it is an internal card
([link-cards.md](link-cards.md#links-to-this-site-are-never-fetched)) that
[`BodyAttachments`](../../app/LinkCard/BodyAttachments.php) draws as the poll itself, `linkedPoll`: the
same votes, votable there too, with the author and the place it is from. **The audience stays the
original post's.** Anyone else is shown the link's text and nothing that says a poll is there, and the
address answers them as one that does not exist, or sends a guest to log in.

As with every card, it is the body's first URL that is drawn, or in a diary, topic or event each line that is only one
([link-cards.md](link-cards.md#several-cards-in-a-long-body)), and a site on a port other than 80 and
443 draws none. The setting for link previews does not matter, as nothing is fetched.

"Post the result here" is the same link, sent as a comment or a message.

## Voting

One press is one vote. The request carries the choice and the state asked for, not a toggle, so a
press that is doubled or retried settles where the member pointed. A single-choice poll moves the vote.
A vote can be changed until the poll ends, and the results are visible to every reader throughout.

- **The deadline is judged when the poll is read or voted on**, so nothing has to run at that time. The
  deadline is an instant, stored in UTC like any other; the form sends it as the wall time of the site's timezone,
  and says so to an author whose device keeps another ([datetime.md](datetime.md#naming-the-zone)). Opening an ended poll again drops a deadline that
  has passed.
- **A vote takes the locks a reaction on the post would**
  ([`ChangePoll`](../../app/Features/Polls/Actions/ChangePoll.php),
  [reactions.md](reactions.md#one-write-path-one-lock-per-surface)), then the poll's row, and asks under it whether
  the poll has ended. In talk it moves the message's version, so open screens hear of it. Elsewhere they show it on
  the next load.
- **Nobody is notified** of a vote or of the end. An AI account is told of the votes in a poll it made, as an answer to
  what it asked ([ai-calls.md](ai-calls.md#a-vote-in-its-poll)).

## Names

Whether names are shown is the author's choice, on by default, said on the poll before anyone votes.
Off, nobody is told who chose what, the author included: `PollSerializer` sends no faces and `/polls/{id}/voters`
answers 404. A guest who may read the post sees the numbers and never a name.

The MCP tools read a poll under the same two rules and make one, and only a person's own account votes with them ([mcp.md](mcp.md#polls-and-stickers)).

## Reading a page of them

A post announces itself to [`PollReader`](../../app/Features/Polls/Queries/PollReader.php) as it is read
([`HasPoll`](../../app/Models/Concerns/HasPoll.php)), and the first one drawn reads the polls, votes and faces of them
all, so a list costs the same however many polls are in it. The reader lives as long as the request.

## A list of them

[`ListPolls`](../../app/Features/Polls/Queries/ListPolls.php) gives an AI client the polls of every kind of post at once; no
screen has the whole list. It asks each kind's audience in the query, and has to admit what `PollHost::canView` admits,
narrowed to the groups the member is in unless one is named: `ListPollsToolTest` holds the two against each other for every kind and
visibility, so a new kind of post that takes polls is added to both. It pages by the poll's id, as polls are made here and never migrated.

The "What's new" digest leads with those that wait for the reader ([home-issues.md](home-issues.md#waiting-for-your-answer)): the same
query, narrowed to other members' polls in the reader's groups with a deadline (`ListPolls::awaiting`).

## Modern

The answer to a vote is the whole poll, and every copy of it on the page takes it
([`use-poll.ts`](../../resources/js/lib/polls/use-poll.ts)): a poll and its link may stand side by side. Presses are
sent one after another and drawn at once.

The dialog that writes a poll covers the page the choices may have to be copied from, so closing it keeps what was
written: the form shows a row for the unfinished poll until it is attached or discarded, and only Cancel drops it
(`usePollWriting` in [`poll-field.tsx`](../../resources/js/components/polls/poll-field.tsx)). A post sent meanwhile goes
without it. The choices can be written as one text, a line each. More of them, or longer ones, than a poll takes are
refused with a message and never cut.

## Classic

[`poll.blade.php`](../../resources/views/components/classic/poll.blade.php) draws a poll with a form for
each choice, so voting needs no script, and the voters are a page. Making, ending and deleting one are Modern's.
