# Diaries

A diary is a member's entry with a numbered comment thread, ported from OpenPNE 3's
`opDiaryPlugin`. Who may read one is the reference case for
[feature-modules.md](feature-modules.md#authorization-and-visibility): the query scope
([`DiaryVisibilityScope`](../../app/Features/Diary/DiaryVisibilityScope.php)) and its row-level twin
([`DiaryAccess`](../../app/Features/Diary/DiaryAccess.php)) answer the same rule, and the web-public
switch is read by both rather than by the controller.

Its author alone edits a diary. A diary is deleted by its author, and a comment by whoever wrote it or by the
author of the diary. The owner of an AI account deletes what it wrote where they can see it
([mcp.md](mcp.md#running-a-bot-member)).

## A title is optional

OpenPNE 3 required one. Here `diaries.title` holds `''` for an entry without one, and
[`DiaryTitle`](../../app/Features/Diary/DiaryTitle.php) answers what each surface asks: `own()` is the
author's title or `''`, `label()` is what names the entry anywhere it has to be named (rows, links,
page titles, confirmations, mail subjects, link cards), falling back to the opening of the body, and
`excerpt()` is the lead-in beside a label, `''` when the label already is that opening. Print the
column itself only after `own()` said there is one.

Two places do not take the label:

- The entry's own page draws no heading for an entry without a title, since the body starts right
  there; Modern keeps its `h1` for screen readers.
- The automatic timeline post says "Untitled". Its line is stored, so a quoted opening would outlive
  the diary being narrowed or deleted, while the link card under it is read live through the diary's
  own gate.

The MCP tools hand the title out as `own()`, next to the excerpt or the body; only the comment feed,
which carries neither, takes the label.

## Comment numbering

`number` is the per-diary sequence a reader cites. [`CreateComment`](../../app/Features/Diary/Actions/CreateComment.php)
takes `max(number) + 1` after locking the parent **diary** row: an empty thread has no comment row to
serialize on, so two commenters would both claim 1.

That lock is the only guard. There is no unique index on `(diary_id, number)` — OpenPNE 3's own index
is not unique and migrated data may already carry duplicates, so a constraint would refuse them at
upgrade time. The writers to keep that true are `CreateComment` (which every surface goes through,
the MCP tool included) and [`DiaryCommentUpgrade`](../../app/Upgrade/Steps/DiaryCommentUpgrade.php),
which copies OpenPNE 3's numbers verbatim rather than re-deriving them.

Deleting a comment leaves the surviving numbers alone, as OpenPNE 3 did: a number is what was cited,
not a position in a dense sequence.

## The thread pages by number

[`DiaryCommentThread`](../../app/Features/Diary/DiaryCommentThread.php) pages by `number`; the boards
page by `id` instead, and for their own reason
([group-boards.md](group-boards.md#comment-threads-page-by-id)): the two pagers are ports of two
different OpenPNE 3 configurations, not one shape that drifted. The `read-diary` MCP tool orders the
same thread by `(number, id)` too. A comment has no page of its own: `DiaryCommentThread::addressOf()` counts what is
newer and gives the page it is on now, with the row's `#comment-ID`.

Modern reuses the same pager, as the boards do, so it does not serialize an unbounded thread in one
response either. Modern shows no size switch — the board pagers have none, and one control set serves
every Modern thread — but the same route parses `size`, so a Classic link at 100 lands on the same
page under Modern.

## The comment-history box

OpenPNE 3 kept a `diary_comment_update` subscription table, written by `PluginDiaryComment::postSave`
only when the commenter is not the diary's owner. That table is not ported, so
[`DiaryCommentHistory`](../../app/Features/Diary/Queries/DiaryCommentHistory.php) derives the same set
from `diary_comments`, and `last_comment_time` is the `MAX` over **non-owner** comments only, so an
owner's follow-up does not lift their own entry in someone else's box. A withdrawn commenter's NULL
`member_id` counts as non-owner: on a surviving diary such a row cannot be the owner's, since an
owner's withdrawal takes their diaries with it.

**Divergence from OpenPNE 3:** the subscription table never rewound when a comment was deleted. The
derived form recomputes from the surviving rows, so a diary drops out once the viewer has no comment
left on it, and deleting whichever non-owner comment was latest moves the box's time back to the one
before it.

## Lists order by created_at, then id

The diary lists that order by posting time order by the `(created_at, id)` tuple
([ordering.md](ordering.md#the-tuple)). OpenPNE 3 ordered them by `created_at` alone, and its
previous / next links walked `id`; here they walk the archive's own tuple
([`AdjacentDiaries`](../../app/Features/Diary/Queries/AdjacentDiaries.php)), so a backdated or
migrated entry is neighboured by its date.

## The archive

[`ArchivePeriod`](../../app/Features/Diary/ArchivePeriod.php)'s half-open range is the shape OpenPNE
3's `addDateQuery` used (`created_at >= begin AND created_at < end`).

[`HasWebPublicDiary`](../../app/Features/Diary/Queries/HasWebPublicDiary.php) (OpenPNE 3
`hasOpenDiary`) is asked before the date is read, so an empty month on an author who does publish
still renders instead of bouncing the visitor to login.

The previous/next navigation of the sidemenu calendar
([`DiaryCalendar`](../../app/Features/Diary/DiaryCalendar.php)) is unbounded, as OpenPNE 3's was.

## Search

The site-wide search screen (`/diary/search`) carries OpenPNE 3's three `op_diary_plugin_search_*`
settings through [`DiarySearch`](../../app/Features/Diary/DiarySearch.php). They do not reach the
Modern member archive's keyword filter, a face OpenPNE 3 never had; under a keyword
that filter spends the `search` rate limit the search screens share. Modern's
[search screen](search.md) follows the settings for its diary tab.

## Reactions

A diary and each of its comments take the emoji reactions of [reactions.md](reactions.md)
([`DiaryReactionController`](../../app/Features/Diary/DiaryReactionController.php)). The lock is the
diary row, for a comment's reaction too: a diary is deleted from its row, and its comments go by FK
cascade while their reactions go by nothing
([`DiaryThreadLock`](../../app/Features/Diary/DiaryThreadLock.php)). Nothing polls the page, so no
watermark moves.
