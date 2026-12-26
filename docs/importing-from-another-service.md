# Making an import file for OpenPNE

These are instructions for an AI. Someone is moving a community from another service (a chat app, a forum, a group page)
to a site that runs OpenPNE, and has given you what they could export from the old one. Turn it into one ZIP file. An
administrator of the site then picks that ZIP on the admin panel's "Import from another service" screen, which checks it,
shows what is in it, and brings it in. You need no access to the site.

Speak with the person in their own language. They may not know what JSON is, and need not.

## What to do

1. Look at everything you were given: file formats, encodings, how times and names are written, where the pictures are,
   and whether it is all there (a saved web page may hold only the first of many). If something is missing that the person
   could still get, such as the media files, tell them, and ask whether to go on without.
2. Write a program that converts all of it, and run it. Never copy messages by hand, never shorten or tidy them, never
   leave out the middle of a long one, and never invent a name, a time or a message.
3. Check the result as described under "Before you hand it over".
4. Give the person the ZIP and the program, and have them keep both: a later import needs the same `id`s. Tell them how
   many groups, posts, people and files are in it, what you left out and why, and anything you had to guess.
5. If the import screen reports problems, the person will paste a list with line numbers. Correct the program, not the
   file by hand, and make the ZIP again.

## The file

A ZIP (without a password) that holds one text file named `openpne-import.jsonl`, and the pictures and other files beside
it:

```
openpne-import.jsonl
files/IMG_0001.jpg
files/minutes.pdf
```

`openpne-import.jsonl` is UTF-8. Each line is one whole JSON object; a line break inside a text is written `\n`.

```
{"type":"import","version":1,"source":"ExampleChat"}
{"type":"group","id":"g1","name":"Hiking club"}
{"type":"person","id":"u7","name":"Hanako"}
{"type":"person","id":"u8","name":"Taro"}
{"type":"message","id":"m100","group":"g1","person":"u7","at":"2026-04-04T09:05:00+09:00","text":"Good morning.\nAre we still on?"}
{"type":"message","id":"m101","group":"g1","person":"u8","at":"2026-04-04T09:06:10+09:00","text":"Yes!","reply_to":"m100","files":["files/IMG_0001.jpg"]}
{"type":"topic","id":"t5","group":"g1","person":"u7","at":"2026-04-01T20:00:00+09:00","title":"What to bring","text":"Water and a hat.","files":["files/minutes.pdf"]}
{"type":"comment","id":"c9","topic":"t5","person":"u8","at":"2026-04-01T21:30:00+09:00","text":"Thanks."}
```

The first line is the one of type `import`. The others can come in any order. A field not listed here is an error, and so
is `null`: leave out a field that has no value.

| Type | Fields | Not required |
|---|---|---|
| `import` | `version` (the number 1), `source` (the name of the old service, up to 64 characters) | |
| `group` | `id`, `name` (up to 64 characters) | |
| `person` | `id`, `name` (as others saw it there, up to 255 characters) | |
| `message` | `id`, `group`, `person`, `at` | `text`, `reply_to`, `files` |
| `topic` | `id`, `group`, `person`, `at`, `title` (one line, up to 255 characters) | `text`, `files` |
| `comment` | `id`, `topic`, `person`, `at` | `text`, `files` |

- **`group`, `person`, `topic`, `reply_to`** name another line by its `id`.
- **`id`** is a string of up to 500 characters, and no two lines of one type share one. See "Ids" below.
- **`at`** is when it was written, as `2026-04-04T09:05:00+09:00` or `2026-04-04T00:05:00Z`. If the export gives a time
  without a time zone, write it without one, as `2026-04-04T09:05:00`: it is then taken for the time zone of the site. Do
  one or the other in the whole file. Do not guess an offset. A count of seconds since 1970 is an exact time: write it
  with `Z`. A fraction of a second can stand, and is not kept.
- **`text`** is plain text, up to 16,000 characters. A message or comment needs `text` or `files` or both. Split a longer
  message or comment into several of the same time, with `/part2`, `/part3` after the id. What does not fit into a topic
  goes into comments on it, by the same person and at the same time.
- **`files`** is a list of up to 200 paths, from the folder `openpne-import.jsonl` is in. Any kind of file can be named,
  in any language, and folders within folders are fine. Members see the last part of the path as the name of the file.
- Messages, and the comments of a topic, are put in order of `at`. Where several have the same `at`, the order of the
  lines decides, so keep the order of the export. `reply_to` can only name an earlier message of the same group.

## What becomes what

- **A room, channel, talk or band** becomes a `group`. The site makes a closed group of it, which only its members can
  read. Its name is the one it had. Where that says little by itself, as "general" does, put the name of the server or
  workspace before it.
- **A person** is whoever is shown as the writer, a bot too. Do not try to tell whether two names are one person: an
  administrator matches the names to members of the site later. Do not make a `person` for the service itself, except
  below.
- **A conversation**, one short message after another, becomes `message` lines.
- **A post that others can comment on**, as on a board, a wall or a forum, becomes a `topic`, and what they wrote under it
  `comment` lines. If it had no title, use the first line of its text, cut to about 60 characters, and keep the whole text
  in `text`.
- **A thread under a chat message** stays in the conversation: `message` lines with `reply_to`.
- **An album** becomes a `topic` with the name of the album as its title and its pictures in `files`.
- **An album or files that do not say who put them there, or when**: ask the person. If they do not know, date the topic
  at the last post of the group, and let its `person` be one named after the service.

Everything someone sent is a post, even when only a mark of it is left. Keep a mark such as "[Photo]" or "[Sticker]" as
the text. Where the export only names or links to a file, write its name in brackets, `[plan.png]`, on a line of its own
after the text, and tell the person which files are missing: they, or you if they let you, may be able to download them.
Never put a link with a token or a signature into the file.

Leave these out, count them, and say how many there were: notices such as "Taro joined", reactions, read marks and calls.

Leave out direct messages between two people, and channels that only some could read, unless the person asks for them by
name. Tell them that you did, and that those who wrote there should agree first. Put no email address, phone number or
other personal detail of the export into `person` or anywhere else; what people wrote in their messages stays as they
wrote it.

Turn the markup of the service into plain text:

- a mention, such as `<@U123>`, into `@` and the name
- a link into its address, with its label before it if that says something else
- `&amp;`, `&lt;`, `&gt;` and the like into the characters, if the export escapes them
- bold, italics and the like into the bare words
- an emoji written as a word, such as `:wave:`, into the emoji, if it is a common one; leave the word otherwise

## Ids

The person may export again later and bring in only what is new. The site knows a group, a person and a post by its `id`,
so the same post has to get the same `id` each time your program runs on a later or longer export.

- Use the ids of the service where the export has them. Put the group's id before one that is unique only within its
  group: `C042/1712189100.000200`.
- Where there is none, make it exactly like this, so that another AI makes the same one later: the `id` of the group, `/`,
  `at` with its seconds (`:00` where the export has none), `/`, and the first 16 hexadecimal digits of the SHA-256 of
  `text` in UTF-8, as you write it but with every space and line break taken out. A post without text has the names of its
  files there. For a comment, put the `id` of its topic in place of the group's. If two come out the same, add `/2`, `/3`
  in their order. The name of the writer is left out, as some services write everyone under the name they have on the day
  of the export. Never use the line number, the date of the export or anything random.
- A group without an id is its name. A topic you dated yourself has the `id` of the group, `/` and its title.
- A person without an id is their name: use it as the `id`. The same person has the same `id` in all groups.
- A post that is on the site already is passed over, and its text stays as it is. Only files are added, where it had
  fewer.
- An `id` counts within one service, by the `source` of the first line. Write `source` the same way each time.

## Before you hand it over

Have a program read the finished ZIP from the start, not the data you wrote it from, and check that:

- every line follows the rules above, every `id` that is named exists, and every path in `files` is in the ZIP
- no file in the ZIP is left unnamed, and none is empty
- the numbers of messages, topics and comments of each group are those of the export, less what you left out on purpose
- the first and the last post, a few from the middle, the longest one, one with a line break, one with a picture and one
  reply are the same as in the export: the name, the time and the words
- running your program twice gives the same ids
