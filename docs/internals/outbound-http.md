# Outbound HTTP

Some features need to dereference a URL a member typed. Doing that turns the server into a
request forwarder for anyone who can post, so every such fetch goes through one seam:
[`App\Outbound`](../../app/Outbound). Nothing else in `app/` may open an outbound connection —
the two exceptions dial addresses an operator configured, never one a member typed:
[`ImgproxyImageProcessor`](../../app/Files/Imgproxy/ImgproxyImageProcessor.php) a single sidecar
([images](images.md), "Processing"), and [`SiteFetcher`](../../app/SiteCheck/SiteFetcher.php) the
site's own `APP_URL`, or the address given to `openpne:check`, for
that command and `openpne:setup` — and
[`OutboundEgressBoundaryTest`](../../tests/Feature/Architecture/OutboundEgressBoundaryTest.php)
fails the build if something else does. A site's own class that posts to a service its administrator chose is
added to that test's list.

The boundary is the point. SSRF defence is not a property of any one call site — it is the property
that *every* fetch went through the guard, so a single unremarkable `Http::get($url)` added later
undoes it no matter how careful this code is. The forbidden set in that test is wider than the HTTP
client (stream wrappers, raw sockets) because those are what someone reaches for when the obvious
call is unavailable.

## What the guard does

[`SafeHttpFetcher`](../../app/Outbound/SafeHttpFetcher.php) is the only entry point.

Nothing reads `~/.netrc`: libcurl's default ignores it, Guzzle never sets
`CURLOPT_NETRC`, and its curl handler refuses the raw option from the `curl` sub-array.

### Addresses the operator chose

The keys of an access proxy and an identity provider's own addresses come from `.env`, or from the document of the
provider named there, and are often inside the operator's network. `toOperatorAddress()` gives a fetcher that
takes any address and port for these, over https alone, and follows no redirect; the rest of the guard, the pin among it, stays.
`OutboundEgressBoundaryTest` names its callers: nothing a member typed may reach it.

## Time spent on slow servers

One queue process often sends everything a site has to send, and a member chooses both the pages the link
cards read and, through the browser, the push services. The timeouts bound one job and not how many there
are, so the time is counted as well ([`WaitAllowance`](../../app/Outbound/WaitAllowance.php)), an answer
that comes just inside its timeout like none at all:

- **Link cards**, where a worker runs: 40 seconds in five minutes for one host, counting its answers of three
  seconds or more, and 100 seconds for the whole site, counting all. The first is counted and asked at every
  hop and for the picture, so that a shortener does not pay for the site it leads to and a page is drawn without
  the picture whose host, or whose oEmbed host, is slow; it keeps a server that is down from putting off the cards of others; the second holds where the slow links name many hosts, and then every
  card may wait. Past either a fetch is put off until the five minutes are over and a little longer, up to
  twenty times, as a timeline shows a card but never asks for one. The row's
  `next_attempt_at` waits with it, so that the pages opened meanwhile queue nothing more. Without a
  worker the link cards have a process of their own and hold up nothing ([runtime.md](runtime.md#queue)).
- **Pushes**: a minute in ten for one member, all devices together; past it the member's pushes are dropped
  until the ten minutes are over. An answer within a second counts at a part of its time, a quarter at the
  least and all of it near the second, so that a lively talk on several devices stays within it. A device whose service kept the site waiting and gave no answer twice in a
  row rests for ten minutes by itself, so that it does not use up the time of a phone that works; of the
  devices that failed once, one is tried at each push. A push service that gave no answer five times in a
  row, whoever the pushes were for, rests as a whole for two minutes
  ([`PushPatience`](../../app/Notifications/Push/PushPatience.php)).
- **Calls of AI accounts** ([ai-calls.md](ai-calls.md)), where a worker runs: a minute in ten for the receivers of one owner, all accounts
  together; past it a call waits as one to a receiver that has just failed does.

Each is asked before a job begins, so a job may pass it by its own timeout.

## Size and time limits

The bytes already collected past a read cap are kept — for HTML they are the useful ones, since `<head>`
comes first. `FetchedResponse` carries `truncated` from the sink rather than from the body length,
because a complete response that happens to be exactly cap-sized is not a truncated one.

The deadlines in `config/openpne.php` are enforced by handing the remaining budget to the per-request
timeout. The bound is not total: name resolution happens before the request and blocks on the system
resolver's own timeout, outside the budget.

No timeout reaches what PHP does with an answer once libcurl has handed it over. Guzzle copies the headers
it already has for each one it adds, so tens of thousands of names, which libcurl lets through, kept a
process busy for most of a minute. Both clients make their responses with
[`BoundedResponse`](../../app/Outbound/BoundedResponse.php), and an answer with more header names than
it takes is a failed request.

## The push endpoint seam

Of the outbound paths to an address the operator did not choose, web push is the one that does not go
through `SafeHttpFetcher`. The requests are made by `minishlink/web-push`, which encrypts the payload
and hands it to an HTTP client; short of reimplementing that encryption there is nowhere to inject the
fetcher. The client itself is built by [`PushClientFactory`](../../app/Outbound/PushClientFactory.php),
so the boundary test above still holds, but that client does not validate a destination or pin a
connection. The app builds it at all because the channel package's own way of building it drops the
options, and none of the pins `config/webpush.php` describes would apply. This is a second seam, and a
weaker one:

- **The URL is not prose a member typed** but the `endpoint` a browser's push service issued, so its
  shape is knowable in advance and is fixed on store by
  [`PushEndpoint`](../../app/Rules/PushEndpoint.php): https, port 443, a named host, no userinfo,
  printable ASCII within the column's width (the store's charset is ascii, so this is also what it
  can hold). An address literal is refused — a real push service is always a name. A host in capitals,
  a written-out port or a character that has to be escaped (`|`) is refused too: no browser spells one, and
  the send's report, which spells the address its own way, would not find the row to expire, to log or to
  count the time of. `Member::routeNotificationForWebPush()`
  asks the same rule at each send, so a row stored under an earlier, looser one is passed over.
- **There is a second transport, and it is unguarded.** `flushPooled()` sends on an async client the
  library discovers from whatever is installed, with no options at all. Today nothing installed
  implements the interface it looks for, so it throws. That is the only thing that keeps the factory's
  pins from being bypassed, and a new transitive dependency would be enough to change it.

None of the three assumptions the seam rests on — that the client this app builds is the one the channel
sends on, that no async client is discoverable, that devices are sent one at a time — belongs to this
app. The last upgrade broke the first and third and introduced the second, and its release notes
named none of them. `WebPushUpstreamAssumptionsTest` asserts all three, so the bump is what goes red.

This app does not take the channel package's route of sending through Laravel's HTTP client, so
global HTTP middleware, request logging and `Http::fake()` do not see push requests.

What is not covered: the host is judged as a **name**, never as an address, so a name that resolves
to a private address is not caught, and there is no connection pin — DNS may answer differently at
send time than it did at store time. Three things bound that residue rather than close it: writing a
row takes a signed-in member and survives a per-member cap; the certificate is checked before a byte of
the request is sent, so an internal host sees a TLS handshake and no more unless it holds one for the
member's name; and **no response body is ever read back to anyone** — the channel consumes status codes only, to expire dead subscriptions, and the client
keeps at most `PushClientFactory::MAX_RESPONSE_BYTES` of a body before aborting the transfer, so an
endpoint that answers at length costs the worker no more than that. Resolving and pinning as `SafeHttpFetcher` does would add
name lookups no option here bounds, past the budget `config/webpush.php` keeps.

The client is reachable only from the push seam, by test — the boundary test would not otherwise stop
anything in `App\Outbound` from fetching on it. The failed-push log quotes a Guzzle message and only
after cutting the endpoint's path and query wherever they are quoted as sent, so it relies on the path
being quoted unaltered rather than on where or whether it is.
