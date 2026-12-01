# Outbound HTTP

Some features need to dereference a URL a member typed. Doing that turns the server into a
request forwarder for anyone who can post, so every such fetch goes through one seam:
[`App\Outbound`](../../app/Outbound). Nothing else in `app/` may open an outbound connection —
the two exceptions dial addresses an operator configured, never one a member typed:
[`ImgproxyImageProcessor`](../../app/Files/Imgproxy/ImgproxyImageProcessor.php) a single sidecar
([images](images.md), "Processing"), and [`SiteFetcher`](../../app/SiteCheck/SiteFetcher.php) the
site's own `APP_URL`, or the address given to `openpne:check` ([runtime](runtime.md), "Site check"), for
that command and `openpne:setup` — and
[`OutboundEgressBoundaryTest`](../../tests/Feature/Architecture/OutboundEgressBoundaryTest.php)
fails the build if something else does.

The boundary is the point. SSRF defence is not a property of any one call site — it is the property
that *every* fetch went through the guard, so a single unremarkable `Http::get($url)` added later
undoes it no matter how careful this code is. The forbidden set in that test is wider than the HTTP
client (stream wrappers, raw sockets) because those are what someone reaches for when the obvious
call is unavailable.

## What the guard does

[`SafeHttpFetcher`](../../app/Outbound/SafeHttpFetcher.php) is the only entry point.

Nothing reads `~/.netrc`: libcurl's default ignores it, Guzzle never sets
`CURLOPT_NETRC`, and its curl handler refuses the raw option from the `curl` sub-array.

A NAT64 **network-specific** prefix is any global prefix the operator chose, so it cannot be
recognised from the address alone. An install behind one must list it in
`OPENPNE_OUTBOUND_DENIED_CIDRS`.

`composer.json` requires `ext-curl`, and the client is built on an explicit `CurlHandler`
([`CurlClientFactory`](../../app/Outbound/CurlClientFactory.php)).
[`OutboundTransportTest`](../../tests/Feature/Outbound/OutboundTransportTest.php) pins the
extension, the libcurl version (`CURLOPT_CONNECT_TO` needs 7.49+) and the handler choice, because
the unit tests drive a fake handler where curl options are inert data. It also puts the whole option
bag through Guzzle's real curl handler configuration, so an option the handler refuses fails the
build rather than every fetch.

## Size and time limits

Read caps are on **decoded** bytes ([`CappedStream`](../../app/Outbound/CappedStream.php)). The bytes
already collected are kept — for HTML they are the useful ones, since `<head>` comes first — along with
the real status and `Content-Type`, which Guzzle attaches to the write-error `ResponseException`.
`FetchedResponse` carries `truncated` from the sink rather than from the body length, because a complete
response that happens to be exactly cap-sized is not a truncated one.

Three deadlines nest, all in `config/openpne.php` under `outbound`: one request, one fetch (a request
plus its redirects), and a whole job. They are enforced by handing the remaining budget to the
per-request timeout.

The bound is not total: name resolution happens before the request and blocks on the system
resolver's own timeout, outside the budget.

## The push endpoint seam

Of the outbound paths to an address the operator did not choose, web push is the one that does not
go through `SafeHttpFetcher`. The requests are made
by `minishlink/web-push`, which encrypts the payload and hands it to an HTTP client; short of
reimplementing that encryption there is nowhere to inject the fetcher. The client itself is built by
[`PushClientFactory`](../../app/Outbound/PushClientFactory.php), so the boundary test above still
holds — the client is constructed inside `App\Outbound` — but what it builds does not
validate a destination or pin a connection. This is a second seam, and it is weaker. What it is,
plainly:

- **The URL is not prose a member typed** but the `endpoint` a browser's push service issued, so its
  shape is knowable in advance and is fixed on store by
  [`PushEndpoint`](../../app/Rules/PushEndpoint.php): https, port 443, a named host, no userinfo,
  printable ASCII within the column's width (the store's charset is ascii, so this is also what it
  can hold). An address literal is refused — a real push service is always a name.
- **The transport is closed to the moves that leave that shape behind**: redirects are not followed
  and the proxy environment variables Guzzle otherwise honours are disabled. A 30x or a proxy is
  exactly what turns a validated https host into a request elsewhere. The response sink is the third
  pin, set by the innermost handler rather than in the option bag (a `sink` there is overridden):
  at most `PushClientFactory::MAX_RESPONSE_BYTES` of a body is kept, the transfer is aborted past
  it, and the status of an aborted answer is handed on so a 404/410 still retires the device.
  Nothing else in that array is pinned. The three cannot be undone from a `curl` sub-array either:
  Guzzle's curl handler refuses the raw proxy, redirect and write-callback options there, and
  `OutboundTransportTest` pins that refusal. That array is still operator config with real reach —
  `CURLOPT_RESOLVE` or `CURLOPT_UNIX_SOCKET_PATH` re-aims the connection and `CURLOPT_USERPWD`
  attaches credentials — which is the same trust the rest of `config/webpush.php` already carries.
  The client is built here at all because the channel package would otherwise build it in a way
  that drops the option bag entirely, and every guarantee here would be config that no longer
  applies.
- **The job is bounded, not just the request.** The library sends a member's devices one at a time,
  so the per-request timeout multiplies by the device cap. That product stays under the notification's
  own `$timeout`, which stays under the queue's `retry_after` — past it the job is handed out again
  mid-send and every reachable device is pushed twice. `WebPushTimeoutBudgetTest` holds the relation
  between the three numbers. It cannot hold it for SQS, where that window is the queue's visibility
  timeout in AWS: a deployment on that driver has to raise it past the job's `$timeout` itself. Nor
  is there a job to bound on an inline queue — there the send runs in the request of whoever caused
  the notification, and the per-request timeout times the device cap is all of it.
- **There is a second transport, and it is unguarded.** `flushPooled()` sends on an async client the
  library discovers from whatever is installed, with no options at all. Nothing implements the
  interface it looks for, so it throws instead — that is the only reason none of the above can be
  bypassed, and a transitive dependency is all it would take to change.

None of the three assumptions those rest on — that the client this app builds is the one the channel
sends on, that no async client is discoverable, that devices are sent one at a time — belong to this
app. The last upgrade broke the first and third and introduced the second, and its release notes
named none of them. `WebPushUpstreamAssumptionsTest` asserts all three, so the bump is what goes red.

This app does not take the channel package's route of sending through Laravel's HTTP client, so
global HTTP middleware, request logging and `Http::fake()` do not see push requests.

What is not covered: the host is judged as a **name**, never as an address, so a name that resolves
to a private address is not caught, and there is no connection pin — DNS may answer differently at
send time than it did at store time. Two things bound that residue rather than close it: writing a
row takes a signed-in member and survives a per-member cap, and **no response body is ever read back
to anyone** — the channel consumes status codes only, to expire dead subscriptions, and the client
keeps at most `PushClientFactory::MAX_RESPONSE_BYTES` of a body before aborting the transfer, so an
endpoint that answers at length costs the worker no more than that (response headers are not
bounded here beyond libcurl's own limits).

The client is reachable only from the push seam, by test — the boundary test would not otherwise stop
anything in `App\Outbound` from fetching on it. Of the paths to an address the operator did not choose,
the failed-push log is the one that quotes a Guzzle message, and only after cutting the endpoint's path
and query wherever they are quoted as sent, so it relies on the path being quoted unaltered rather than
on where or whether it is.
