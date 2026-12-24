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

## Size and time limits

The bytes already collected past a read cap are kept — for HTML they are the useful ones, since `<head>`
comes first. `FetchedResponse` carries `truncated` from the sink rather than from the body length,
because a complete response that happens to be exactly cap-sized is not a truncated one.

The deadlines in `config/openpne.php` are enforced by handing the remaining budget to the per-request
timeout. The bound is not total: name resolution happens before the request and blocks on the system
resolver's own timeout, outside the budget.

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
  can hold). An address literal is refused — a real push service is always a name. A host in capitals or
  a written-out port is refused too: no browser spells one, and the send's report, which spells the
  address the short way, would not find the row to expire or to log. `Member::routeNotificationForWebPush()`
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
endpoint that answers at length costs the worker no more than that (response headers are not
bounded here beyond libcurl's own limits). Resolving and pinning as `SafeHttpFetcher` does would add
name lookups no option here bounds: ten devices on slow names of a member's own would hold the job, or on
an inline queue somebody else's request, past the budget `config/webpush.php` keeps.

The client is reachable only from the push seam, by test — the boundary test would not otherwise stop
anything in `App\Outbound` from fetching on it. The failed-push log quotes a Guzzle message and only
after cutting the endpoint's path and query wherever they are quoted as sent, so it relies on the path
being quoted unaltered rather than on where or whether it is.
