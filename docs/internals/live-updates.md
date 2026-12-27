# Live updates

An open talk or message conversation asks for what is new every 8 seconds. A poll still on its way is not cut off by the next: on a
line whose answers take longer than the interval, none would then ever arrive. It is left alone for about two intervals, so that polls do not pile up on such a line, and
then the next goes beside it, as an answer can also be lost. At most four are on their way, and an answer lets go of those asked before it.
Answers may come out of order, so changes to messages older than what the page holds are dropped.

Where the operator can keep a process running, that process, the **hub**, tells the page when to ask, and the interval grows to a
minute. The hub is optional by contract: a
shared host cannot run one, so everything here is only an earlier start to a poll that would have run anyway, and a failure
anywhere costs time and nothing else.

```
write ──► PHP ── POST room/5 ──► bin/live-hub.php ── data: room/5 ──► open page ── GET …/messages?after= ──► PHP
```

**The hub is told a name, never a message.** Who may read what stays one decision, taken by the same request as before. A
message sent along would have to be judged for each reader by the one who writes it, and a second copy of the rules (reactions,
a card that arrives late, what the reader may edit) would have to agree with the first.

## The ticket

[`LiveHub::ticket()`](../../app/Live/LiveHub.php) is a signed token that names one conversation. It comes as the `live` prop
of the page, and later in the answer of a poll that asks with `live=1`, so it is handed out behind the same gate as the messages
and needs no route or judgement of its own. It lasts ten minutes: a member removed from a group can learn for that long
*that* something was said there, never what.

The page asks for a new one after three quarters of that, opens the new connection before it lets go of the old, and asks once whenever a connection opens, for what was
written before it did ([`live.ts`](../../resources/js/lib/live.ts)). It holds a connection only while the tab is visible, reads it with
`fetch()` and not `EventSource` (which cannot send the token, and hides a refusal and the heartbeat), and takes 75 seconds without
a heartbeat for a hub that hangs. A page that cannot connect tries again later each time, up to every 5 to 10 minutes.

Badges and the list of rooms are not told: that would hold a connection for every open page of the site rather than for the
open conversations.

Being told does not cut off a poll that is still running either: on a slow line, in a lively room, none would ever finish. The poll runs once more
after it instead. One that failed or filled its page is followed after the ordinary 8 seconds, not a minute.

## Telling

`LiveHub::changed()` is called where a talk message is written, where its reactions version moves (a reaction, an edit, a late link
card) and where a direct message is sent. It tells the hub after the commit, and after the answer has gone out, so a hub that
hangs keeps a PHP process for half a second and nobody waiting. It is called before the notices are queued because a site
without a worker delivers those in the same place, in order.

## What it costs PHP

Being told at once is only cheaper than asking while a room is quiet: in a lively one every message would have every reader ask, and
report what they read. So the hub tells a conversation at once and then holds the next word back, longer the more pages have it
open (`PAUSE_PER_PAGE`). With 100 readers in one room, on the same machine:

| messages a minute | PHP CPU, asking | PHP CPU, told | seen after, asking | seen after, told |
|---|---|---|---|---|
| 3 | 54% | 41% | 4.1 s | 0.7 s |
| 30 | 94% | 96% | 4.1 s | 3.1 s |

(With few readers a message is seen after 0.2 to 0.3 s.) The page itself also waits 2 seconds between two polls, which bounds the cost with a hub that does not
hold back, and reads the badges again at most every 30 seconds while it reports what was read. The pause has to stay under
`BroadcastGroupMessagePosted::GRACE_SECONDS`, or a member who sits in the room would be sent notices of what is about to appear in it.

## The hub

[`bin/live-hub.php`](../../bin/live-hub.php) is one file without the framework or a package, for two reasons: it holds no more memory
than it has to, and a server with many sites runs one copy for all of them. A page costs it a few kilobytes, less than what the web
server in front keeps.

- **Sites are kept apart by their secrets.** A token names its site (`iss`) and is checked with the secret of that site, and a
  topic is only ever looked up together with the site it came from.
- **It speaks the part of the [Mercure](https://mercure.rocks/spec) protocol used here**: `GET` with `match`, `POST` with `topic`, and the
  `at+jwt` tokens with `authorization_details`. A server of that protocol can stand in its place.
- **`stream_select()` counts to 1024**, hence 950 pages for a process. Workers share the listening socket and pass each word on to one another.
  At most 16, as each holds a way to every other. They read a socket whose other end the first process holds, and so end with it even when it is killed.
- `GET /up` answers the number of pages (one worker's), on the hub's own port only.

Its tests ([`HubProcessTest`](../../tests/Feature/Live/HubProcessTest.php)) run the file as a process, with the tokens the application makes.
