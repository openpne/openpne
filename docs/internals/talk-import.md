# Conversations of other services

An administrator brings the talk of another service into group talk: `/admin/talk-imports`. This is not the move from
OpenPNE 3 (`app/Upgrade`): there is no database to read, only what a service lets its users export.

## Who reads the export

The browser does (`resources/js/admin/imports`). It opens the ZIP, tells the service by what is in the files, and sends the
chosen conversations in batches of up to 200 messages and one request a file. So:

- an export of any size works under a small `upload_max_filesize` and a short `max_execution_time`;
- nothing the administrator did not choose reaches the server, direct messages above all;
- a run that breaks off is run again with the same files, and goes on from there.

`archive.ts` reads a ZIP from its list at the end and inflates one file at a time with the browser's own
`DecompressionStream`; the whole of it is never in memory. Each service has a file of its own that turns an export into the
`Conversation` of `types.ts`, and `run.ts` sends it, strictly one request after another: ids keep the order of what was said in
the same second.

## What is written

| Table | Holds |
|---|---|
| `talk_imports` | the service, a hash of the conversation's own key there, and the group made for it |
| `imported_authors` | who wrote, by the name they had, and the member they were matched to |
| `imported_messages` | a hash of each message's own key, and the message it became; null once that was deleted here |

A conversation becomes a new group: joined on approval, read by its members only, with the administrator as its admin.
`imported_messages` is what makes a second run add only what is new, and what keeps a message deleted here from coming back.

A message of an import has `imported_author_id`, and a `member_id` only once the author is matched. Read who said it through
`GroupMessage::speaker()` or `speakerName()`, never `author` alone, which is null for both a withdrawn member and an author
nobody was matched to. The reference of an unmatched author has a negative id: it tells two of them apart and has no profile.

Nobody is told: no notice, mail, unread mark or link card is made, since nobody is speaking now.

## Matching an author

`LinkImportedAuthor` hands the messages to a member, who joins the groups concerned. Undone, the messages go back to the old
name and the memberships stay. After a matched member withdraws, the message is a withdrawn member's: `linked_at` stays, so the
old name does not return. Deleting a group deletes the authors none of whose words are left (`DeleteGroup`).

## Keys and times

| Service | Key of a message | Time |
|---|---|---|
| LINE | the minute, the text, and which of the same it is | to the minute, on the phone's clock |
| Slack | `ts` | exact |
| Discord | the message's id | exact |
| WhatsApp | the date, the name, the text, and which of the same it is | on the phone's clock |
| CSV | the `id` column, or as WhatsApp | an offset where the table gives one |

A time without an offset is taken for the site's time zone. LINE's second messages of one minute get the seconds 1, 2, 3, so
that they stay in order. Its key leaves out the name, because LINE writes everyone under the name they have on the day of the
export. An author of LINE or WhatsApp is only a name: two people of one name are one author.

## Files an export only links to

Slack and Discord give addresses. `LinkedFile` fetches them through `SafeHttpFetcher`, from the hosts
`ImportSource::fileHosts()` names and over HTTPS alone. A redirect elsewhere, or a web page in place of the file, counts as
not fetched. Slack's address carries a token to the workspace's files; it is neither stored nor logged.

## Not brought in

Direct messages of a Slack workspace, reactions, polls, edits, and notices such as who joined. The screen counts what it
leaves out. A LINE export holds no pictures at all; those saved from its albums and chosen beside the text go to the end of the
talk, one message for each album.
