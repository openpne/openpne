# Voice calls in a talk

Up to 4 members of a group speak with each other from its talk. The voices go from browser to browser (WebRTC), each to every
other; the site only introduces them, over ordinary requests. So a shared host without a process that keeps running can have
calls too, and a call costs it a small request from each person every few seconds.

Off unless `OPENPNE_CALLS` is set. Modern only.

```
B ── POST talk/call ──► PHP: a row in talk_call_people, answered with who is there
B ── POST talk/call/7  offers for A ──► PHP: rows in talk_call_signals
A ── POST talk/call/6 ──► PHP: answered with B's offer, and the row goes with A's next request
A ── POST talk/call/6  an answer for B ──► … ──► B
A ◄════════ voices, and who is muted ════════► B
```

## Who is in a call

[`TalkCall`](../../app/Features/GroupTalk/Call/TalkCall.php) keeps one row for each browser in a call. A member is in one
call on one device: joining again takes the place of the row before, whose browser is answered 410 and ends. There is no row for the
call itself, which is only that somebody is in it.

- **A browser that says nothing for 30 seconds is gone.** Its row is passed over, and deleted when somebody joins, so no
  scheduled task is needed.
- **Membership of the group is asked at every request**, and a browser lets go of whoever is not on the list it is answered
  with. Who is removed from the group is cut off by the others within seconds, whatever their own browser does.
- The first to come writes an ordinary message, so that a call is notified as each member chose for that talk, by the means
  that are there.

## Connecting

Who came later offers and who was there answers, always, so that two offers never cross
([`peer.ts`](../../resources/js/lib/call/peer.ts)). An offer leaves with the addresses found in 0.4 seconds, and later ones
follow. The offering side starts a new round when a line breaks or a round comes to nothing in 12 seconds. A signal is kept until its
reader says it was read, so an answer of the server that is lost costs only time.

A browser asks every second while it connects, every 3 while it is alone and every 5 once connected. Who connects to somebody new has
the others ask at once, over the lines that already stand. With a hub ([live-updates.md](live-updates.md)) each browser is told
on a topic of its own, `call/{person}`, as the hub holds the second word on a topic back.

The call lives outside the pages ([`call.ts`](../../resources/js/lib/call/call.ts)) and goes on from page to page. Loading the document anew
ends it.

## What a call shows

- Those in a call can find out each other's IP address. The member is told before the first call.
- A STUN server sees the address of whoever joins. The operator names one; there is no default.
- The voices are encrypted between the browsers, also through a relay. The keys are introduced by the site, as everything
  else is.
- `Permissions-Policy` lets the site's own pages ask for the microphone while calls are on, on every member page, as the visits after the
  first bring no headers of their own.

## Setting it up

`OPENPNE_CALL_STUN` names a STUN server. Without one only browsers on the same network, or both with IPv6, find each other. Some
connections cannot reach each other even so: a mobile one that gives each destination a port of its own with a home router, or two such, or
one that lets no UDP out. They need a relay (`OPENPNE_CALL_TURN`, coturn with `use-auth-secret`), which carries every byte of their voices.
One relay serves any number of sites: a password is worked out from the shared secret and lasts 12 hours.
