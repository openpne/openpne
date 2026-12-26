# Importing from another service

An administrator brings the groups of another service into this site: `/admin/imports`. This is not the move from OpenPNE 3
(`app/Upgrade`), which reads a database.

## One format, and no readers

Services change what they export without notice, and there is no end of them. So this site reads none of them. It reads one
format of its own, and the person who moves has an AI convert what they exported.
[docs/importing-from-another-service.md](../importing-from-another-service.md) is written for that AI and has to be enough by
itself: the screen hands out that very file. A reader for a single service does not belong here.

`resources/js/admin/imports/format.ts` is the format in code. It says everything that is wrong with a file at once, each
fault with its line, and the screen has that list ready to copy: the AI corrects its program from it. The list is in
English alone, as the instructions are. When the format changes, change both, and see that a file of the older version is
still read or is refused with a message that says so. Try a change of the instructions with an AI that has not seen this
repository.

## Who reads the file

The browser does. It opens the ZIP, checks the whole of it, shows what is inside, and sends the chosen groups in batches of
up to 200 posts and one request a file. So:

- a file of any size works under a small `upload_max_filesize` and a short `max_execution_time`;
- nothing the administrator did not choose reaches the server;
- a run that breaks off is run again with the same file, and goes on from there.

`archive.ts` reads a ZIP from its list at the end and inflates one file at a time with the browser's own
`DecompressionStream`; the whole of it is never in memory. `run.ts` sends a group strictly one request after another, topics
first, then comments, then messages: ids keep the order of what was written in the same second.

The server checks each post again (`ImportedPost`), for its own safety and not to explain.

## What is written

| Table | Holds |
|---|---|
| `imported_groups` | the name of the service, a hash of the group's own id there, and the group made for it |
| `imported_authors` | who wrote, by the name they had, and the member they were matched to |
| `imported_posts` | a hash of each post's own id, and the message, topic or comment it became; all null once that was deleted here |

A group of the file becomes a new group: joined on approval, read by its members only, with the administrator as its admin.
`imported_posts` is what makes a second run add only what is new, and what keeps a post deleted here from coming back. A new
comment on a topic deleted here is kept as deleted too.

An imported post has `imported_author_id`, and a `member_id` only once the author is matched. Read who wrote a message, a
topic or a topic's comment through `speaker()` or `speakerName()` (`HasImportedAuthor`), never through the member alone, who is null for
both a withdrawn member and an author nobody was matched to. The reference of an unmatched author has a negative id: it tells
two of them apart and has no profile.

Nobody is told: no notice, mail, unread mark or link card is made, since nobody is writing now.

An imported topic can have more files than a form takes (`PostImages::MAX_IMAGES`). It can still be edited, and takes no
further file (`ImageEdit::exceedsCap()`).

## Matching an author

`LinkImportedAuthor` hands the posts to a member, who joins the groups concerned. Undone, the posts go back to the old name
and the memberships stay. After a matched member withdraws, the post is a withdrawn member's: `linked_at` stays, so the old
name does not return. Deleting a group deletes the authors none of whose posts are left (`DeleteGroup`).

## Times

A time without an offset is taken for the site's time zone, as many services export the clock of a phone. A file has offsets
on all of its times or on none, so that they can be put in order.
