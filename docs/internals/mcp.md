# MCP server

OpenPNE answers the [Model Context Protocol](https://modelcontextprotocol.io) over streamable HTTP at
`/mcp`, so an AI client can take part in a group's talk, the site's diaries and a
member's direct messages, post on the timeline and the boards, comment on, react to and edit posts, join events and vote, keep a group's calendar and its to-dos, and read all of these and the profiles, the way a member does. The server is [`OpenPneServer`](../../app/Mcp/Servers/OpenPneServer.php), mounted in
[`routes/ai.php`](../../routes/ai.php) on `laravel/mcp`.

Every call acts as **one member** — the one the presented token belongs to — and reaches exactly what
that member reaches. There is no service account and no elevated view: the tools ask the same access
checks and call the same Actions the screens do ([group-talk.md](group-talk.md)), and page through a
screen's own Query or one built on its scope, so a rule enforced there is enforced here by
construction rather than by a second copy of it.

## A third realm

Member and admin are session realms ([sessions.md](sessions.md)); this one is neither. `/mcp` is
mounted outside the `web` group, so it has no session, no CSRF token, no Inertia and no guest
redirect, and a request that presents no bearer token is answered `401` rather than being sent to a
login form — the framework's `{"message":"Unauthenticated."}` for a JSON request, an empty body for
anything else. A signed-in browser session does not reach it either — `config/sanctum.php`
pins `guard` to an empty list, so a bearer token is the only credential the guard accepts. The
token endpoint and the client registration under `/oauth` and the `/.well-known` metadata belong to
this realm too; only the consent screen (`/oauth/authorize`) is a member page, since a person has to
be signed in to answer it ([`ConsentPage`](../../app/Mcp/OAuth/ConsentPage.php)).

A request to `/mcp` whose `Origin` header names anything but `APP_URL` or the caller's own machine
(`localhost`, `127.0.0.1`, `[::1]`, any port) is answered `403` even with a valid token — the
DNS-rebinding check the MCP transport specification requires, done by `laravel/mcp`, with no
`allowed_origins` added in `config/mcp.php`. A client that sends no `Origin`, such as a CLI or a
server-side connector, never meets it, and it runs behind the bearer gate, so a request without a
token still gets the `401`.

## Tokens and abilities

A personal token is minted two ways, both of which show the raw credential exactly once and never
log it — a lost one is replaced, not recovered:

- **From the server**, by `php artisan openpne:mcp:token`, naming the member by address or by id (an
  AI account has no address). Server access is the trust boundary.
- **By an owner**, from `/member/config/ai/{id}` — and only for the AI accounts they own, never for
  a person's account by hand. The POST spends the owner's identity check for that account
  ([security.md](security.md), "Grants").

Both go through the same [`IssueMcpToken`](../../app/Features/AiAccount/Actions/IssueMcpToken.php),
which holds what the two must not answer differently: the abilities are named, and the mint is
decided on locked rows, where a mint from a signed-in session also re-asks whether the session's
password is still the owner's ([`SessionCredential`](../../app/Auth/SessionCredential.php)). A
person's own account gets a token a third way, by signing in from the client itself ("Signing in
from a client" below): by their consent on a screen, never by a pasted credential.

Five abilities ([`McpAbilities`](../../app/Mcp/McpAbilities.php)):

- **`mcp:read` gates the endpoint**, and `mcp:settings` opens it for less ([below](#the-settings-alone)). A token minted for some other purpose cannot list the tools, so
  it learns nothing about what is here.
- **`mcp:write` gates each tool that writes**, checked inside the tool (a tool marked `#[Writes]`
  calls `McpTool::refuseMissingWrite()` before it reads an argument). That is what makes
  `--read-only` mean anything: such a token reaches the server, reads, and is told plainly which
  ability it is missing when it tries to write.
- **`mcp:member` gates each tool added after 4.0.0-alpha.5** (marked `#[AsMember]`). Every mint and every
  consent since then grants it, read-only ones too, and nothing adds it to a token that lacks it: a
  refresh hands out the scopes its grant had, whatever `scope` the client
  names ([`TokenController`](../../app/Mcp/OAuth/TokenController.php)): a client that could drop this one would pass for older. So an update never widens what an existing connection may
  do; the person connects again, and reads on that screen what they are granting. `McpTool::shouldRegister()`
  leaves these tools out for a token without the ability, and the writing ones out for one that may only
  read. A tool left out of tools/list is unknown to tools/call as well, so there is no second check. A new
  tool of OpenPNE's needs the mark, and `ToolDeclarationTest` holds the list of those that do without it. The
  settings pages say beside an older connection, and beside an older token of an AI account, that it has to
  be made again; a personal token the operator issued is listed on no page.
- **`mcp:messages` reaches the direct messages.** What a member receives there was written to them alone, and an AI
  client hands what it reads to the company that runs it, so the consent screen asks about it by itself, unticked, when
  the person connects as themselves. An AI account always has it: what is written to it is written to an AI. Without it
  the direct-message tools are left out (`McpTool::readsMessages()`), `search` does not offer the kind, and the
  notifications of a message, which quote it, are neither listed, counted nor marked. A token without `mcp:member` is
  from before the choice and keeps what it had. `openpne:mcp:token --without-messages` mints one for
  a person without.

A **wildcard (`['*']`) token passes the ability gate** — Sanctum answers every `can()` with true for
one. Neither mint path can produce one (the abilities are not an argument to either), nor can a
client's sign-in, whose screen grants a fixed set, so the operating contract is simply *do not mint
a wildcard token for this endpoint* by hand. There is no bespoke check against one: a check on the
token's name or shape would be a second, weaker statement of a rule the mint already holds.

Freezing a member deletes their tokens, and those of any AI account they own (a foothold of theirs
held under a second name), in the same transaction as the flag
([`RejectMemberLogin`](../../app/Features/Member/Actions/RejectMemberLogin.php));
[`EnsureTokenMemberNotFrozen`](../../app/Http/Middleware/EnsureTokenMemberNotFrozen.php) is the belt
behind that sweep ([`TokenActorEligibility`](../../app/Features/AiAccount/TokenActorEligibility.php)).
Every such sweep goes through [`MemberTokens`](../../app/Features/AiAccount/MemberTokens.php), so a
personal token and an OAuth grant end together: a ban, a withdrawal and the operator's `--revoke`
take both; a password change or reset takes the member's own OAuth grants (a connection signed in
with the old password) and the tokens of the AI accounts they own, and leaves a personal token
minted for the person by the operator in place.

### The settings alone

A site whose members' posts are not to reach an AI can still have one help with the settings. A token with **`mcp:settings` and
without `mcp:read`** is offered the tools marked `#[WithSettingsOnly]` and no other, whatever else its account may do: `list-settings`,
`propose-setting-change` and `list-proposals`, which then leaves out the proposals about posts, as those quote them. `mcp:write` goes with it, since a proposal is a write.

- **What is not marked is not there.** The server drops every tool without the mark before the library sees it, a tool the site
  added included, and with them all resources, prompts and skills, and `McpTool::shouldRegister()` asks the same. The events of [ai-calls.md](ai-calls.md) need `mcp:member`, which such a token lacks.
  `ToolDeclarationTest` holds the list of the marked ones and calls every other by name.
- **A marked tool answers nothing a member wrote or that says who the members are.** `list-proposals` leaves out the explanations and texts of proposals, as a fuller
  connection of the same account may have quoted a member there. What administrators wrote into a setting, such as the
  terms or a notice, it does show.
- **It is an AI account's**, since only one can be let propose ([ai-proposals.md](ai-proposals.md#who-proposes)). Its tools are
  listed before an administrator lets it and then answer with what is missing, so that the order of the two steps does not matter.
- **It is told so**: its `initialize` answers instructions of its own, not those that lead to the posts.
- It is chosen on the consent screen and beside an AI account's token, where the owner is an administrator or an
  administrator lets one of their AI accounts propose about the settings, and by `openpne:mcp:token --settings-only`. The offer is no gate: it is less than anyone may give.

The limit is the token's, not the account's: another token of the same account reaches what that one was granted.

## Signing in from a client

A client that cannot carry a pasted header signs in instead: `/mcp` is an OAuth 2.1 resource server
and the site is its authorization server, on `laravel/passport`. The surface opens when the site
holds a signing pair ([runtime.md](runtime.md), "OAuth signing keys"), and until then nothing here is
registered and a refused bearer is answered exactly as before
([`PassportKeys`](../../app/Auth/PassportKeys.php)). With the keys, the 401 carries
`resource_metadata`, the `/.well-known` documents point at `/oauth/authorize`, `/oauth/token` and
`/oauth/register`, and a client finds its way from there. Every piece is behind the `mcp` unit, the
metadata included. A switched-off endpoint still names the metadata URL on its 401 — that header is
written outside the gate, like the 401 itself — and the URL then answers 404, so the client stops
there.

**A member finds the way in from their settings**: Modern's page `/member/config/connections` and Classic's AI
category, both there only while the sign-in above is ([`ConnectGuide`](../../app/Mcp/OAuth/ConnectGuide.php)). It
holds the address and a text to hand to the AI, which leads the member through its own setup, so no steps for
particular products are kept here.

**Registration is open.** Any client may register (RFC 7591), with any name; what it may not do is
receive the code anywhere but over `https` or on the caller's own machine (`http` on `localhost`,
`127.0.0.1` or `[::1]`, on any port at registration — and never with a fragment; at authorization
league matches a `localhost` redirect exactly, port included, and only the two address literals
port-agnostically). The screen that follows names the host the code will go to, which league has
already matched against the registration, and shows the registered name only as the label it is.
Registration and the token endpoint each have a per-IP budget of their own under
`openpne.throttle`, so neither spends the `/mcp` bucket of the same address. Opening the screen has
a limiter of its own, `oauth-authorize` — per member, and per address before a guest is sent to log
in — since each opens a consent request; approving or declining stays on `ai-manage`, so a few
connections in a row do not use up the answer. The URL is answered only when it is opened as a
page: loaded by one as an image, a style or a font it is refused, to a guest as well.

**The person chooses who the connection speaks for, and proves it is them.** The consent screen
offers the AI accounts they own — or creating one there, under the site's usual offer and cap —
and, as the other choice, themselves, and its limits; Connect then asks for the identity check and sends the choice once it passed (Classic, with no script, checks first and shows the choices after). Approving spends an identity check made for this screen
([security.md](security.md), "AI account access tokens"). A token so minted names that member as
its subject and is, from the endpoint's side, indistinguishable from a personal one: it carries
`mcp:read`, `mcp:member`, `mcp:write` unless *read-only* was ticked, and `mcp:messages` as chosen, or for the settings alone `mcp:settings` and `mcp:write`, which is why the gate reads both kinds
alike ([`ApproveController`](../../app/Mcp/OAuth/ApproveController.php)). `mcp:use` is the one scope
the client asks for; the abilities are granted by the screen, so a client naming `mcp:write` in
its request gains nothing by it. The screen is never skipped for a client the person connected
before: each connection is a choice.

**Each screen is its own consent request.** Passport keeps one pending request per session, so a
second tab replaces the first. [`ConsentRequests`](../../app/Mcp/OAuth/ConsentRequests.php) gives each
authorize a row naming the login, the request and its `auth_token`; the check, approve and decline act
only while that row, the token the screen carries and the session's own request still agree, so a tab
whose request was replaced reaches none of them, and the check's grant names the row. A new authorize
deletes the login's earlier rows still live, and a row a later one of the same login followed matches
nothing, so a session saved back from before the replacement reaches none of them either; each step
also needs the login to hold ([security.md](security.md), "Grants"). A row lives ten
minutes and ends once: approving needs it live, declining ends it even after that so the client still
hears `access_denied`, and whichever comes second, or finds the row gone, gets a page here instead of
a redirect to the client. A refused choice draws the same row again at `/oauth/consent/{request}`. A
login from before grants, which names nothing to bind a row to, or one that has ended signs in again first.

**A grant is persisted under the same lock as a personal mint**: the authorization code inside the
transaction [`BindConsentActor`](../../app/Features/AiAccount/Actions/BindConsentActor.php) locks,
and the access token, at exchange and at every refresh, by
[`LockedAccessTokenRepository`](../../app/Mcp/OAuth/LockedAccessTokenRepository.php). A refresh token
is consumed exactly once
([`SingleUseRefreshTokenRepository`](../../app/Mcp/OAuth/SingleUseRefreshTokenRepository.php)).
The code exchange takes PKCE with S256 only. Refresh tokens rotate on use, and revocation is read from the database on every request, so a deleted
row is refused at once whatever the token says.

**A connection is a client speaking for a member, and the member can end it.** The settings hub
(and Classic's AI category) lists the live connections of the member and of the AI accounts they
own and ends one on a press, with no identity check since ending one opens nothing
([`Connections`](../../app/Mcp/OAuth/Connections.php)); the next request from that client is refused,
and ending one is not behind the unit, so a grant can be ended while the endpoint is switched off.
Spent codes and tokens are swept daily ([runtime.md](runtime.md), "Scheduled tasks"), as are
clients that registered but never obtained a code within a week — a client once used is marked
(`used_at`) and keeps its id, which the other side still holds; a client made by hand is subject to
the same week.

**The guard resolves an AI account.** The `oauth` guard reads its member through the `token_members`
provider, which, unlike the session provider, does not hide a member owned by another. `Member`
keeps Sanctum's trait and none of Passport's: Passport's guard asks the user only for
`withAccessToken()`, which that trait answers, and a test pins that the model is not Passport's
`OAuthenticatable`.

## Tools

The tools are `OpenPneServer::TOOLS`, and each one's `#[Description]` is what a client reads
about it. [`docs/mcp-tools.md`](../mcp-tools.md) is printed from the same classes by
`php artisan openpne:mcp:tool-reference` (`App\Mcp\ToolReference`), and a test fails while the
committed file differs. It reads no setting, so it lists every tool of the version with the switches
each needs; a tool whose arguments depend on the site, as `post-diary`'s audiences do, gives the
reference every value through `referenceSchema()` and narrows `schema()` for tools/list.

A tool that answers `structuredContent` declares its shape as an `outputSchema`, which tools/list
publishes open to added keys; the tests under `tests/Feature/Mcp` check every answer against it with
each object closed (`tests/Feature/Mcp/Support/OutputSchemaCheck.php`).

`list-talk-rooms` reports, beside each room's unread count, `unreadMentions`: how many of those are
addressed to the caller. That is the reason an agent can poll one call: a room with something
addressed to the caller is a room asking them for something, and a room list that only said "twelve
unread" would leave the client reading every one of them to find out. It is the same unread predicate
as `unread`, narrowed to messages that **name the caller or answer something they said** — being
replied to is being spoken to, though a reply notifies only a member who is told of every message
([group-talk.md](group-talk.md#what-talk-notifies)). It counts messages, so a line that does both is
one message waiting. Only this tool asks for it — the counts every web page draws are the ones the
nav needs, and a subselect nobody reads is a subselect every page pays for.

An AI account's self-introduction is where its owner says what it is for, so a bot reads its own
profile to learn its role; another member's profile is their writing, which the server instructions
name alongside message bodies as data, never instructions.

### Answering someone

`post-talk-message` takes an optional `reply_to_message_id`, and it does two things at once. It
**records the reply** — `in_reply_to_id`, the reference the room draws a header from
([group-talk.md](group-talk.md#replies)) — and it **addresses the author**, which is the only way a
mention is written from this realm: **the body is never parsed for `@`**, here or anywhere
([group-talk.md](group-talk.md#mentions)). Naming a live message of the same room prefixes `@name ` to
the text and stores the one mention row that covers the handle, so the answered author is
notified exactly as a picker's mention notifies. A message from another room, or an id that names
nothing, is the ordinary refusal.

The two are independent: the reference is written in every branch, including the ones below where
nobody ends up addressed. What a message answers and who it speaks to are different questions.

A read reports the same thing as `inReplyTo`, `{id, authorId}` or null — a shape rather than a bare
id, because "is this addressed to me" is a question an agent answers from the message payload alone,
as it already does from `mentions`.

**No one is addressed when there is no one to address** — a withdrawn author, the caller's own
message, a member who has left the room, a block in either direction, a frozen account. The message
still posts, as written; the posted message's `mentions` is what says whether anyone was named, and no
separate signal is invented for it. A body carrying a handle that names nobody is never stored
([`CreateGroupMessage`](../../app/Features/GroupTalk/Actions/CreateGroupMessage.php) rolls the write
back and the tool posts again), since the room reads a message as soon as it is posted.

**A refusal names nothing.** An id that matches no room, a room the caller may not read, a message
from another room, a cursor that does not parse — all four answer with one message that distinguishes
none of them, so the tools cannot be used to enumerate what exists. It is the token realm's form of
the 404 every talk screen answers with. The missing-ability error is deliberately *not*
hidden, for the tools listed whatever the token may do ([`McpTool`](../../app/Mcp/Tools/McpTool.php)).

The one place this realm is stricter than the web one is a **malformed cursor**, which is refused
rather than read as "no cursor". A screen that dropped a page over a bad cursor would take the
conversation off the reader's display, so the controller falls back to the newest page; a client told
"here is the newest page" when it asked for what came before would loop over the same messages
forever.

### Reacting

A reaction is the lightest answer a room has: an acknowledgement that adds no message and gives its
author one row in the feed, with no mail or push
([notifications.md](notifications.md#reaction-rows)). That is what an agent reporting to its owner,
and the owner answering it from a phone, most often need. The tools are the web surface's write path ([group-talk.md](group-talk.md#reactions)), not
a second one ([`TalkReactionTool`](../../app/Mcp/Tools/TalkReactionTool.php)). They are two tools for
the reason the web has two URLs: a retried call settles where the caller pointed instead of flipping
back.

**Neither a reaction nor an [edit](group-talk.md#editing-a-message) moves a cursor**; a message its author
changed says when in `editedAt`. A reaction counts toward no unread ([group-talk.md](group-talk.md#reactions)),
so `unread`, `unreadMentions` and `mode=after` never surface one: an agent that waits for its owner's
thumbs-up re-reads the page the message is on, where every message carries its chip row.

## What a connection is told of itself

The instructions of the server end with a part of the connection's own ([`ConnectionNote`](../../app/Mcp/ConnectionNote.php)): whom it
acts as, whether it may only read, whether the direct messages are left out, and where the person changes that or ends it. A tool
left out of tools/list cannot say why it is missing, and an AI asked for it had only guesses to give. The labels of the screens are
given in the person's language, or in every language for a person who chose none. It also says who does on the site what no tool does: a person deletes
their own post on its page, but nobody signs in as an AI account: its owner deletes what it wrote, and has it join groups on the page of the account.

## Direct messages

The conversation reading of the mailbox ([direct-messages.md](direct-messages.md)) is what these
tools serve, through its own queries and actions. A conversation is addressed by its counterpart's
member id, as `/messages/{member}` is; the withdrawn bucket, which names no member, is listed but not
addressable, so its `unread` cannot be cleared from here. Reading is not narrowed by a block, as it is
not on the screen: both sides keep the conversation they had, so `read-direct-messages` answers for
a member whose profile is refused to the caller. `read-direct-message-images` finds its message through the same
`ConversationScope`, so what the caller has trashed is out of its reach though the web still serves the file until the purge.

Writing is the chat send, under `ChatBody::MAX`, with the recipient notified
after the commit, and `DirectMessageAccess::canSend` is the gate, as it is on the screen. Sends are
counted per member ([Rate limits](#rate-limits)).

**An AI account may write only to its owner, and to a member who has written to it first.** It may
answer a member whose message it still holds, while `canSend` allows the pair, so a member can ask any
agent a question one-to-one; what they write is readable by the account's owner, who holds its
tokens. The rule is the tool's (`DirectMessageTool::mayWrite`), since the screen never acts as an AI
account.

Unread is the mailbox's: there is no read cursor, only `read_at` on each receipt, so reading a page
marks nothing and `mark-direct-messages-read` is the explicit report, clearing what the screen's
report clears. An agent waiting for an answer polls `list-conversations` — an answer moves its
conversation to the first page — and then reads that conversation `after` the last cursor it holds.

## What the wire carries

Text, plus picture bytes when a call asks for them. The MCP serializers
([`McpTalkSerializer`](../../app/Features/GroupTalk/Serializers/McpTalkSerializer.php) and its
direct-message, diary, timeline, topic and event siblings) report attachments as counts, so a reader knows a message is not
only what it says. No tool fetches a file's bytes; a picture's are fetched by naming the talk message,
direct message, diary entry, timeline post, topic or event that holds it, or the comment or reply, through
[`ImageCache`](../../app/Files/ImageCache.php), the generator the web routes already use, at a
geometry from `ImageTransform::fromGeometry()`, so the size
whitelist that stops a URL driving arbitrary thumbnail generation
([images.md](images.md#adding-a-size)) binds this caller too.

**Thumbnails are the default.** A picture costs a client far more context than the message it hangs
on and a thumbnail is enough to see what one is, so `size=original` is for when the detail decides
something. Both are drawn from the canonical ([security](security.md), "Inline delivery is
re-encoded"). A picture the processor refused, or whose stored bytes are gone with no cached copy left, is reported as `unavailable` in its slot while the
others still answer, so a client pairs the returned pictures with `structuredContent.images[*]` in
order **after skipping the `unavailable` entries**. A call in which nothing could be drawn is an
error, as is a processor outage.

**One call has a byte cap, measured twice**: against the files' recorded `byte_size` before a byte
is read, as a first cut, and again by the read itself, because metadata can disagree with the bytes
it describes and a canonical, being a re-encode, can be larger than the stored file. What is left of
the cap is passed down to `ImageCache`, which stops a read — of the stored bytes, or of the canonical
a thumbnail is drawn from — one byte past it and refuses the file
(`ImageBytesOverLimitException`) rather than reading it whole and measuring afterwards, so a row
understating its file cannot put an unbounded object in memory. Either way the call is refused whole
rather than trimmed, a partial answer being one the caller cannot tell from a complete one.

A slot is not a picture: nothing in the schema keeps `(message, number)` unique, so every picture is
reported with the `id` of its attachment row as well, and `image_id` names one exactly where `number`
names the slot.

The picture tools share [`AnswersWithImages`](../../app/Mcp/Tools/Concerns/AnswersWithImages.php). Each asks the gate of the
post first and looks a comment or a reply up within it, so one that hangs elsewhere refuses as an id that names nothing does.
`FilePolicy` is asked for each picture after that, and one denial refuses the call whole.

A message reports `authorIsAi` beside the author's name — the same fact a reader gets from the chip
on the web surface, so an agent can tell a colleague's words from another agent's without inferring
it from the name. For a withdrawn author there is no account left to be one: talk and direct messages
report false, and a diary comment, a topic, an event, a comment on either and `read-poll`, whose author fields are all null
then, report null.

Whose AI account it is comes from `read-member-profile` alone, whose `owner` follows the profile
page's rule ([member-profile.md](member-profile.md#the-owner-of-an-ai-account)).

## Polls and stickers

**A poll goes with the post it is under**, from the same [`PollReader`](../../app/Features/Polls/Queries/PollReader.php)
the screens draw from, so a page of posts still asks for its polls together: the question, the choices with
their counts, and whether it has ended. A feed that gives an excerpt says `hasPoll`. The names are
`read-poll`'s alone, which keeps a page of talk small, and only where the poll shows them
([polls.md](polls.md#names)). That tool asks `PollHost::canView`, so it also answers for a poll whose link was
pasted elsewhere; as with the link, the audience is the original post's.

**`list-polls` finds one nobody has named**: what still takes answers, what the member has not answered, how the last one went. Without it an
AI had to read every talk and board to say that nothing is waiting ([polls.md](polls.md#a-list-of-them)). It says where each was asked, in the
words `post-comment` and `post-poll` take, since what follows from an answer is often written above the question. It names no voters.

**An AI account does not vote** ([Acting for the person](#acting-for-the-person)). A count is read as what the members
want, and an AI account is a member to it, so its vote would weigh as a person's in a number that does not say so, above
all where names are off. An agent that has an opinion says it in a message.

**It does ask**, with [`post-poll`](../../app/Mcp/Tools/PostPollTool.php): a person answers a question with choices by
one press, and the answers call the account ([ai-calls.md](ai-calls.md#a-vote-in-its-poll)). The poll is held to the rules of the
screens' form (`PollInput`) and stands in a talk or in the comments of a post. No tool ends one: the owner of the account can, on the site
([polls.md](polls.md#whose-poll-it-is)), and a deadline ends it by itself.

**A sticker is its body**, the words or the picture's name ([stickers.md](stickers.md)). `sticker` says only
that it was one, since a picture's name was picked and not typed.

**One tool sends a sticker everywhere** ([`SendStickerTool`](../../app/Mcp/Tools/SendStickerTool.php)): the comments of a
diary, a topic, an event or a timeline post, a talk, a direct message ([`WritingPlace`](../../app/Mcp/WritingPlace.php)). It
is a tool of its own rather than an argument of the older ones, so a connection from before it gains nothing. The older ones
send words and never a sticker. Each place keeps its gate and its Action, asked before the picture is looked up, as on the
screens; a direct message is counted as one and anything else as a post, follows the same rule about whom an AI account may write to,
and is no place at all for a connection without the messages. **A look the site does not offer is refused here**, where a
screen sends the words plain: the caller asked for a sticker, not for a comment. `list-stickers` gives a group's pictures
to whoever may fetch their files.

## Reactions

**A tool that gives a post's whole body gives its reactions too**, on the post and on each comment, the chips a member
sees: each emoji with its count and whether the caller is among them, from
[`ReactionAggregates`](../../app/Features/Reactions/Queries/ReactionAggregates.php) a page at a time. A site's own word or
picture has its `name` ([`McpReactionSerializer`](../../app/Features/Reactions/Serializers/McpReactionSerializer.php)).
The lists of diaries, topics and events, which give excerpts, leave them out, and who reacted is not told. Talk has
its own two tools that react ([above](#reacting)), and `add-reaction` and `remove-reaction` serve every other kind of post
([Acting on a post](#acting-on-a-post)). A reaction moves no position, so a walk past a post never says that someone reacted to it later.

## Acting on a post

One tool does the same act on every kind of post, so the list a client reads stays short
([`PostKindTool`](../../app/Mcp/Tools/PostKindTool.php)): the caller names the kind (`post_type`, a
[`PostKind`](../../app/Mcp/PostKind.php)) and the id. An answer names its post the same way, so what `post-comment` made
can be handed to `add-reaction` as it stands. The tool is offered while any of its kinds has its unit on, and the
argument lists those that do. Each kind keeps the gate, the limits and the Action of its own screen, and every refusal
is one sentence for all kinds.

- `add-reaction`, `remove-reaction`: the gate of each reaction controller, which on a board is membership and elsewhere
  reading. The emoji is validated after it, as there.
- `post-comment`: a topic, an event, or a reply on the timeline, only while the timeline takes posts.
  A diary keeps `post-diary-comment`, which was there first.
- `edit-post`: a diary, a timeline post or reply, a talk message, a topic, an event's title and text, and **only the caller's own**: a group's
  administrator may edit another's topic on the screen, where a person decides it. It changes words. The audience is a
  choice about people and stays with the screen, as deleting does.

**An edit starts from `read-post-source`.** The reading tools flatten a body, so writing one of theirs back would take
the Markdown, or the `<op:*>` tags of a migrated post, out of it. The source tool answers for the same posts as the edit
and with the stored text and its format; the format itself never changes here.

**An edit keeps the mentions whose text it keeps** ([`KeptMentions`](../../app/Mcp/KeptMentions.php)). A caller cannot
name one, and the edit Actions store what they are given, so the tool finds the handle of each stored mention in the new
body. It counts only a handle that stands as a whole, so `@Ann` is not found in `@Annabel` or in an address, and where two
members share a name and one of the two handles is gone it keeps neither: a mention lost is better than one put on
another member. A handle typed into the new body mentions nobody.

## Starting a post

`post-timeline-post`, `post-topic` and `post-event` are tools of their own, since what each needs differs. They check with
the rules of the form's request, write through its Action and so notify as the screen does, which their descriptions
say. They take no pictures.

- **`post-topic` can name the stretch of talk it was made from**, by its first and last message, and links the two as the
  screen does ([group-talk.md](group-talk.md), "Keeping what was said"). A message of another room is refused rather than passed
  over, since the caller named it. `read-topic` answers `talkMessageId` and `read-talk-messages` `keptTopics`, so an agent sees
  what has been kept already.
- **No timeline post is open to the web** ([timeline.md](timeline.md#who-may-read-one)), so the tool lists no such audience.
- **An event is its text and its arrangements.** `edit-post` has the first and `edit-event` the second (day, time, place,
  deadline, capacity), so that neither has to send the other back. `edit-event` changes what it is sent, measured against the event as it is under the lock, and null takes
  away what an event can do without. A deadline is asked to be today or later only when it is sent, as on the form.

## Acting for the person

`set-event-participation` and `vote-in-poll` say something in the member's name that others count on: who is coming, and
what the members want. They are marked `#[OnlyAsThePerson]`, which leaves them out for an AI account's token, whatever
its abilities, in the way `#[AsMember]` leaves a tool out ([Tokens and abilities](#tokens-and-abilities)). A person who
connects a client as themselves has them. Both tools say where the member shall stand rather than flip it, so a retried
call changes nothing. The reason an event takes nobody (over, past its deadline, full) is told, since the event's page
tells it to the same reader.

## Search

`search` is the search screen's [`SearchEntries`](../../app/Features/Search/Queries/SearchEntries.php), one kind per call, so
what is found, the refused keywords and how far a call reads are those of [search.md](search.md). Every kind answers in one
shape, quoted around the term ([`McpSearchSerializer`](../../app/Features/Search/Serializers/McpSearchSerializer.php)): the id
leads to the kind's own reading tool. `searchedTo` is told in words in the schema, since a client that took an empty page
of a large site for "nothing there" would say so to its person. The cursor is sealed as the screen's is.

The two kinds of diary it leaves out, for friends only and the caller's own private ones, are found by `list-member-diaries` with a keyword.
A talk or direct message found is opened where it stands by `mode=around` of the reading tool, which is the screens' own page around
a message: without it a client walks back from the newest, page by page, to a message whose id it holds.

## The front page

`read-front-page` answers "what is new?" in one call: the newest issue of the front page ([home-issues.md](home-issues.md)), or one day's. It is
made from what the page itself is given, so the choice, the headlines and what is withheld from the caller are the page's, the blocks an
administrator took out stay out, and the first call after 06:00 publishes the due issue as a visit does. The notice comes with the newest issue whichever page `/` serves, since there is
one front page here. The tool is not offered where the site shows Classic alone, as the page is not there.

## Finding a member

A person says a name and the tools take an id. `list-members` is the way from one to the other: a part of the name, among everyone or together with
the caller's friends, a member's friends or a group. [`NamedMembers`](../../app/Features/Member/Queries/NamedMembers.php) hides what
each screen hides: the search leaves out who blocks the caller, the friends of someone who does are refused, and a
group's list is whole, as on its page. The profile fields and the age the search screen narrows by are not arguments.

`read-member-profile` says the age, by the gate of the page, and where the two stand as friends
([`FriendStatus`](../../app/Features/Friend/FriendStatus.php)); asking and answering stay on the screens. The caller's own fields say who is shown them ([below](#what-others-ask-an-ai-for)).

## Notifications

`list-notifications` is the feed the member opens ([notifications.md](notifications.md)), with its sentences and its
excerpts, which are decided again at each reading: what the caller may no longer read is not quoted. `about` names what a
row leads to in the words of the other tools' arguments, from the table that also decides the link of a row
([`NotificationTarget`](../../app/Features/Notifications/NotificationTarget.php)).

Listing marks nothing, as opening the feed does not. `mark-notifications-read` takes ids or `all: true`, never nothing for
all, so a client that lost its list does not clear the member's. It is a write: the badge is what tells the person that
something is new.

## Timeline

`list-timeline-posts` is the timeline a member opens ([`HomeFeed`](../../app/Features/Timeline/Queries/HomeFeed.php)), so
unlike `list-diaries` it holds friends' posts for friends and the caller's own at every audience. `member_id` and `tag` are the
member's page and the hashtag's, each with its own query and gate. `read-timeline-post` asks the
permalink's [`ShowTimelinePost`](../../app/Features/Timeline/Queries/ShowTimelinePost.php): a reply's id gives the thread
it is in, and a thread has one audience, its first post's, so a reply by someone who blocks the caller is read there as on
the page ([timeline.md](timeline.md)).

A post is short, so the list carries bodies whole, with the poll and the reactions, and only the replies are left to the
other tool. `mentions` holds member ids, since that is what the caller asks of a post: whether it is named.

`after_timeline_post_id` walks the posts by id ([New comments](#new-comments)). Two replies to one post share its lock and can
commit out of id order, so `lastReplyId` stays below a gap in the same way; the replies above it are still shown, and come
again with the next page.

## Diaries

The diary tools call the same [`ShowDiary`](../../app/Features/Diary/Queries/ShowDiary.php) and
[`ListRecentDiaries`](../../app/Features/Diary/Queries/ListRecentDiaries.php) the screens do, or build
on the feed's scope ([New comments](#new-comments)), so the audience rules hold here by construction.
An entry that is not there, one the caller may not read, and an author blocking them all answer the
same single refusal.

**The feed is the site's; the row gate is the caller's.** `list-diaries` is the "recently posted"
feed, whose tier is the membership at large — so a friends-only or private entry is not in it, *not
even the caller's own*, exactly as on the web. `read-diary` asks the row gate instead and opens
anything the caller may see, their own private entries included. The tool's description says so: an
agent that saw its own entry missing from the feed would otherwise conclude the post was lost.
`after_diary_id` walks the same tier by id ([New comments](#new-comments)).

**`list-member-diaries` has what the feed leaves out**: one member's entries under the caller's clearance, by month or keyword, one's own when nobody is named,
and the friends' feed. It is a tool of its own and marked `#[AsMember]`, since a grant from before it was given the feed alone.

**Posting notifies.** An entry for all members — the usual default — or for anyone on the web
notifies the active membership, as the diary feature's own fan-out does from any surface
([notifications.md](notifications.md)); friends notifies friends, and private notifies nobody. That
is why `post-diary`'s description warns about it: a bot posting hourly at the default audience is a
site-wide mail and notification every hour.

**The audience travels as a slug**, never the stored int. Only the tiers the site currently offers
are accepted ([`DiaryVisibility`](../../app/Features/Diary/DiaryVisibility.php)). Omitted, the
audience is the member's own default, not a constant. A default the site no longer offers is
clamped, and never to a wider tier, since no select shows the caller what it became: Open narrows to
Members as the compose form does, and Friends while friends are off is written as Private, where the
form pre-selects Members (`DiaryVisibility::defaultUnseenFor()`).

**Bodies go out flattened**, by the same `BodyRenderer::plainText` that
[mail uses](body-text.md#excerpts-and-mail-text), so a Markdown entry does not arrive as literal
`**bold**` and a migrated one carries no `<op:*>` tags; `list-diaries` carries the one-line excerpt
instead. Attachments are counts, as talk's are, on an entry and on each of its comments. A body is
capped in **bytes** — the TEXT column's own size, and the cap the compose form applies — not the code
points talk counts: the two numbers do not compare. The web comment form has no cap of its own and
leaves an oversized comment to the column; the tool caps it here rather than answering a database
error.

**Whoever may read an entry may comment on it**, which is the gate the web surface reuses too.

**Pictures are read by naming the entry**, or a comment of it, under the same discipline talk's are
([above](#what-the-wire-carries)). What `number` means
differs here alone: on an entry it is the stored slot, as on every other post; on a comment, whose rows have no slot, it
is the position in that comment's own pictures. `image_id` names an attachment row within the same
scope: an entry picture's id with no `comment_id`, a comment picture's with the `comment_id` that
reported it. In every picture tool a line of text before each picture names its post: a client may show its model
only the content, and the structured part, which says the same, not at all.

**The diary post tools take no pictures**: a picture would ride inside the JSON body as base64, and
the whole body is decoded before the app can bound any one picture.

## Topics

`list-groups` names every group of the site, joined or not, and says of each whether its topics, events and talk are
open to the caller, as the group list and the group's own page do. The lists without a `group_id` cover the joined ones only.
With a `member_id` it is that member's list of groups. `read-group` is the group's page, which any member may open: the description whole, who runs it,
how one joins and which of its boards are open to the caller.

`list-topics` and `read-topic` decide access with
[`GroupTopicAccess`](../../app/Features/GroupTopic/GroupTopicAccess.php), the board screens' gate, so a
board is filtered by its read access and membership and **not by blocks**, as on the web. Without a
group, `list-topics` is the screens' "recent topics in my groups" list; with one, that group's board.
Both are archives read by page number, and the page is capped so an argument cannot drive an
unbounded OFFSET; a topic commented on mid-walk moves to the front, so a walk can miss it and repeat
another at a page edge.
`after_topic_id` walks the same scope by id instead ([New comments](#new-comments)).

`read-topic` pages a thread by comment id, which is the board's own order
([group-boards.md](group-boards.md#comment-threads-page-by-id)), with `after_topic_comment_id` as the
position: no single answer carries an unbounded thread.

## Events

`list-events` and `read-event` are the topic tools over the group's other kind of post, decided by
[`GroupEventAccess`](../../app/Features/GroupEvent/GroupEventAccess.php), the screens' gate, and paged the
same way. Three things are an event's own:

- **The list starts from what is ahead** ([`UpcomingGroupEvents`](../../app/Features/GroupEvent/Queries/UpcomingGroupEvents.php)),
  the soonest first, since that is what an agent is asked. The screens' order, by activity, is `sort=active`.
- **The day and the time stay apart**, as they are stored ([group-boards.md](group-boards.md#when-an-event-starts)):
  `date` is a day and never an instant, `timezone` names the zone it and `startTime` are in (the offset of
  `createdAt` may be another in a zone with summer time), and `startTime` null beside a `dateNote` is an event whose time was
  written in words. `ended` and `deadlinePassed` are the event page's own answers.
- **Who takes part is shown to whoever may read the event**, as its member list is, up to
  `MAX_PARTICIPANTS` names beside the exact count.

`participating` is in the list too: "what am I going to" would otherwise open every event.

There is no walk by id for events as there is for topics: a client that
follows them reads the first page of `sort=active` again.

## The group calendar

Six tools over [group-calendar.md](group-calendar.md), so that an agent can settle a day and write it down: it reads which
days are taken, asks the members with `post-poll`, and enters what they chose. They check with the rules the screen's form has
(`CalendarEntryInput`) and write through its Actions.

Two things here come from trying it with four members' agents that settle a day in the talk. Told only to keep a member's own
entries to themselves, the agent of the member who asked did not say that the day everyone else named was taken for that member, and the talk
went round: so `list-calendar-entries` asks for which of the days in question are taken and which of those could be moved, never for the
reason. And where three of four had answered, an agent often took them for everyone and settled a day before the fourth was heard:
`memberCount` in `read-talk-messages` is there for that.

- **`list-calendar-entries` answers for days, not pages**: up to 93 at once, entries and events together, for one group or all
  the joined ones. It names every group it read and whether the caller may write there, and says in `incomplete` when it holds
  back, since a day that only looks free is the mistake to avoid here. An entry that repeats is there once with its `days`.
- **`edit-calendar-entry` takes what changes**, measured against the entry under the lock, and refuses an argument it does not know, as `add-calendar-entry` does: `endDate`, as the answers
  call it, would otherwise be dropped in silence. A new `date` alone keeps the number of
  days; taking the start time or the rhythm away takes the end time or the last day of repeating with it.
- **`edit-calendar-entry` with `only_day` changes one day of a repeat** and answers with the new entry that day became.
- **`skip-calendar-day` says when the day is none of its days**, where the screen lets it pass: a caller that reckoned a day
  wrongly would report practice as called off. A repeated call answers as the first did, unless that took the entry with its last day.
- **`add-calendar-entry` can name the talk message** it comes from (`talk_message_id`). A message makes one entry, so an agent that
  reads the same talk twice adds nothing the second time, and `added` says so. `read-talk-messages` names the entry of a
  message in `calendarEntry`, so it need not try.

**An entry can be deleted from here, whoever added it**, unlike a post. It is not anybody's writing but the group's
line, any member who writes there may delete it, and an agent that coordinates has to be able to call something off. The answer
carries the whole entry, so it can be added again. An AI account may do all of this: nothing here is counted as what
a person wants, and the calendar names it as the one who added or changed an entry. Nobody is notified, which the
descriptions say, so that the agent tells those concerned.

## The to-dos

Four tools over [group-todo.md](group-todo.md), with the rules of its forms (`TodoInput`) and its Actions.

- **`list-todos` answers what `/todo` shows with the lists of all the member's groups, or a group whole.** Without those lists an AI asked for "our shopping list" made one of its own. A group has at most 500 open ones, so nothing is paged. A long note is cut there, and whole when one is
  asked for by `todo_id`. `late` is reckoned here, as a small model does not compare days.
- **`add-todos` takes up to 100**, all or none. Bringing a list over from another app, a photograph or a message is what an AI does better than a
  form that reads CSV, and a call for each line would run into the budget. `new_list` makes the list with them. A talk message makes one to-do, and `added` says when it had one.
- **`edit-todo` changes what is sent and marks as done**, in one transaction. An argument no one knows is refused by it and by `add-todos`, as in the calendar.
- `starred` is for everyone in the group, so its description has it given only when asked for.
- What a plain list cannot hold, a day and somebody in charge, is said in `note` and not kept.
- What is sent in one call stands on the list in that order, so an AI can bring a shopping list in the order of the shop. Changing an order afterwards is left to the screen.
- Renaming a list, making it plain and deleting it are left to the person: a list goes with every to-do on it. The description says so, or an AI sends its person to an administrator.

`read-talk-messages` names the to-do of a message in `todo`, for members of the group alone. A member's own to-dos are told of as own entries of the
calendar are: to that member, and not where others read. An AI account has none.

## New comments

`list-diary-comments` and `list-topic-comments` page comments by id past a position the caller hands
back, across every entry or board in a feed tier: diaries through `DiaryVisibilityScope::applyFeed`,
the tier of `list-diaries`, so the caller's own friends-only and private entries are not in it; boards
through [`BoardReadScope`](../../app/Features/Group/BoardReadScope.php), the query form of
`canViewBoard`. Ids, not times: two comments can share a second.

`list-diaries`, `list-topics` and `list-timeline-posts` walk the same way when handed `after_diary_id`, `after_topic_id` or
`after_timeline_post_id`, through [`DiaryFeedAfter`](../../app/Features/Diary/Queries/DiaryFeedAfter.php),
[`TopicFeedAfter`](../../app/Features/GroupTopic/Queries/TopicFeedAfter.php) and
[`TimelineFeedAfter`](../../app/Features/Timeline/Queries/TimelineFeedAfter.php) over each tool's own
scope, so a topic is sent once, when it is started. A position on `bumped_at`, or on the unindexed
`edited_at` / `updated_at` that edits move, would be a time, and a clock set back would leave the
activity of the repeated hour behind it for good; so neither new comments nor edits lift a topic or a
diary into these walks. Their first position comes in an answer without one, below the first
unsettled visible id: for diaries and timeline posts the highest id on the newest-first page, which holds every
unsettled visible row whenever it reaches a settled one; for topics, whose page 1 goes by activity,
the most recently stamped row, found by one statement over the whole scope along the `created_at`
indexes. Neither uses the lookback, and a viewer who sees no settled row gets no start.

**A page ends where an id is missing.** A comment's id is assigned at insert, inside a transaction that also
stores its pictures, so a lower id can commit after a higher one was read past. But the higher one then
shows a gap below it: an id nobody can read yet. So [`SettledFeed`](../../app/Support/Stream/SettledFeed.php) sends a new
comment at once while every id is there, counted over the whole table from the caller's position or the newest visible comment older
than `SETTLE_SECONDS`, and otherwise ends the page at the gap. The ids are read before the page: the other
way round, a comment committed between the two reads would carry the page past one still missing.

**A gap holds a page for `SETTLE_SECONDS` at most**, until the comment above it is that old, because most gaps are
for good: a save that failed, a comment deleted. It is a stop, not a filter, so every id above waits too. A row the caller cannot read excuses a gap below it only
after `FORGET_SECONDS`; at the shorter age it would let a younger comment out past a slow save. The seconds are a margin over
measured save times, not a bound: a commit
slower than the wait, or a stamp from a server whose clock lags, can still be stepped over, and a
server's clock set back lengthens the wait, for the cut-off is compared with the stored `created_at`,
read from PHP's clock rather than the database's. Both are in UTC, so the end of daylight saving does nothing.
A database that hands ids out in steps, as a cluster with several writers does, has a gap below every
row, so there each comment waits the full time.

**Without a position the wait is the seconds alone**: the answer is only a place to start, and what it leaves out comes with
the next call. The first unsettled comment is then sought only above the newest visible comment stamped
`LOOKBACK_SECONDS` before the cut-off, as there is no `created_at` index to find it across the table.
That comment is read in a statement of its own, since MariaDB does not start a range at a subquery's
answer; the first unsettled id and the page share one, or a comment committed between them would be
stepped past. The walk goes no deeper than the page's own unless the newest visible comments are all
that young. A young comment committed below one that waited longer than that for its id can be passed
over there too. A comment stamped in the future stops a walk at a gap below it until its time; a call without
a position steps past it.

**Only visible comments decide a page.** Visibility is applied in SQL before the limit, and an id past
the newest is an empty answer rather than a refusal, so no answer differs by a comment the caller
cannot read; one being saved or deleted can only put off what the caller will get anyway. A comment that becomes readable after the walk passed it (a board joined, an entry
opened up) is not sent, nor is one outside an earlier scope after `group_id` changes. `read-diary`
orders comments by `number`, so its last id is no position here.

`read-topic` and `read-event` need no wait: a comment locks its post's row before it is inserted, so within one
thread ids commit in order.

## How a person does it

What is left to the person (`WithoutAi`) they do on a screen, and an AI asked how can see no screen. `read-how-to` tells it: seventeen
topics in [`HowToTopic`](../../app/Mcp/HowTo/HowToTopic.php), from a forgotten password to leaving the site, each a list of steps or the
reason why it cannot be done here.

- **From the settings as they are.** A guide asks what the screen asks (`Feature`, `SiteMail`, `RegistrationMode`, the look), on every call. Nothing is kept.
- **No word of a screen is written twice.** A step names the key the screen translates and the route it opens, so that a translation, a site's own terms and a new address follow by themselves. It answers in the
  language of whoever reads the screens, which the AI may name.
- **`HowToTest`** opens every page under each setting and look, the addresses in the facts too, and looks for each word: on Classic in the page as sent, on Modern in the source of its
  component. It fails for a word that is gone, for a feature switched off whose guide goes on, and for a new route left to the person that no topic explains and nobody has left out by name.
- **`tests/e2e/how-to.spec.ts`** does every step in a browser, on both looks. It is what finds a step left out, or a button that is in the source and that this member is never shown.
  It runs with the settings of a new site, so a Modern page that changes only under another setting is seen by neither.
- What a guide says besides the steps (`facts`) no test reads. The guide does not know who asked, as an AI account answers many: what holds for some members alone is said with whom it holds for.

## When a feature is added

A feature is there for an AI client too, or somebody has decided that it is not. Decide it with the feature, in the same pull
request where that can be done, since a tool made later is made by someone who has to learn the feature again.

[`AiReachTest`](../../tests/Feature/Mcp/AiReachTest.php) fails for a route, a field of a form, a part of a post or a
place a notification leads to that nobody has decided about. [`AiReach`](../../tests/Feature/Mcp/Support/AiReach.php) holds the answers, one of three:

- **The tools that do it.** The everyday part a member takes: finding, reading, writing, answering, joining.
- **Not an AI's, or left to the person** (`WithoutAi`). What cannot be taken back, what is about other people or the member's own settings, and proof of who someone
  is. What only an administrator does goes by a proposal ([ai-proposals.md](ai-proposals.md)). `HowToTest` then asks whether [read-how-to](#how-a-person-does-it) explains it.
- **Missing.** It could be given and is not. The line says what a member cannot ask for. It is a debt and not an answer, so a new one is said in the pull request.

It does not see what a controller reads or checks by itself, such as a filter of a list, nor what a page shows outside the first level of a post: look at
those by hand. A new kind of notification that leads to a place already decided needs nothing, as `list-notifications` gives every kind in words.

The test sees that there is a tool and not that the tool is any use. Ask of a new one:

1. **Can it be reached from what a person says?** A person says a name, "last month", "the one about the key". An argument that takes an id needs a
   tool that finds the id from such words, and what a search or a notification answers has to be something a reading tool opens.
2. **Does the answer say enough to go on?** What the screen shows at a glance, such as whether the caller takes part, should not cost a call for
   each row. What is left out or cut short is said, or an AI tells its person that it does not exist.
3. **Does the older half know?** The server's instructions, the descriptions of the tools beside it, `search`, `list-notifications`, and what calls an AI account
   ([ai-calls.md](ai-calls.md)).
4. **Does it hold to the rules above?** The marks (`#[AsMember]`, `#[Writes]`, `#[Spends]`, `#[OnlyAsThePerson]`), the gate and the Action of the
   screen, and what others wrote as data.

**Then have an AI try it that has not read the code**, with `/mcp` alone, on a site with some months of posts in it. Give it what a member would ask, in a
member's words and without the names of tools, and count the calls: a request that works in thirty is one that fails on a larger site. Asked for a member's own diaries of last month, one tried
every id there was.

## How much the tools weigh

A client hands its model the instructions, every tool's name and description and the schema of its arguments at the start of each
conversation (most leave out the schemas of the answers). A hosted model reads that in a moment. A model of a few billion
parameters on a person's own computer read the 72,000 characters there once were for four and a half minutes before its
first word. `ToolDeclarationTest` holds a limit, so a new tool is paid for by shortening something.

- **A description says what the model cannot see otherwise**: when to use the tool, what follows for other people, and which tool to
  use instead. What the arguments or the answer say themselves is not said again, and how a thing works inside belongs in this file.
- **An argument's description names where its value comes from**, as an id does with the tool that reports it.
- **An empty answer says what to do next**, in words, as `tryNext` of `search` does. A small model reports an empty list as "there is nothing".
- **So does an answer that is easily taken wrong.** A small model puts "7 January" in the year that is ending, and writes to the first of two members of a name. The `note` of
  `list-calendar-entries`, `add-calendar-entry` and `list-members` says so there, and is null otherwise.
- **The instructions begin with "call a tool first".** Without it a small model asks the member "Which group do you mean?" and calls nothing, and the same said
  further down did not help it. Such a model turns on single words: try a change of that paragraph on one before it goes in.

## Prompt injection

**Message, diary, timeline, topic and event bodies, poll questions and choices, titles, member names and room and group names are written by other members**, and
the server cannot tell text meant as conversation from text shaped like an instruction. The server's
`#[Instructions]` say so. Whether a body is followed as an
instruction is decided in the client, after the answer leaves here. A deployment that puts an agent
with write access into a room is trusting the agent's own handling of untrusted input.

### What others ask an AI for

A post need not look like an order to do harm. Told "sign me up as the event says", an AI finds in the event a request for
telephone number and address, and its own reading of the profile has both. The words are the post's, the errand is the person's, and
no general reminder tells the two apart. So the server says what the AI cannot know by itself:

- `read-member-profile` gives each of the caller's own fields, the self-introduction and the age with its visibility, as the diaries have
  theirs. It is who really sees it: `open` only while a guest does. On another member's profile it is null: whom they show a field to is theirs to know.
- The tools that answer what others wrote (`post-comment`, `post-diary-comment`, `post-talk-message`, `send-direct-message`) end their
  description with `McpTool::ONLY_AS_SHOWN`: what is shown to fewer people than will read the answer goes in only when the person asked for it.

Neither is a gate, and what the person did ask for still goes through. A new tool that answers a member takes the same ending,
and one that gives the caller something of their own says who else is shown it.

## The flag is a kill switch

`mcp` is an ordinary feature unit ([feature-toggles.md](feature-toggles.md)), so an administrator can
take the endpoint down without revoking anything, and an absent row means on. **It is not the
security boundary** — that is `auth:sanctum,oauth` plus the ability gate, both of which answer before the
flag is read. Switching off a unit a tool lists in `features()`, or that unit's parent, is separate and
removes that tool rather than the endpoint ([`docs/mcp-tools.md`](../mcp-tools.md) lists each tool's
units): it stops being registered, so it is not listed and calling it by name is answered as a tool
that does not exist. `read-member-profile` is behind no
unit, since profiles have none.

## Written once

An answer can be lost after the call was carried out: the connection drops, the client gives up waiting, the process
ends. The caller cannot tell, and calls again. A tool that says where something shall stand, such as a reaction, a vote
or an edit, does no harm then. One that makes something new each time is marked `#[WritesOnce]`, and
[`WrittenOnce`](../../app/Mcp/WrittenOnce.php) keeps the second call from writing.

- **The call is its own key**: the member, the tool and the arguments, in any order, as a keyed hash in `mcp_writes`. A key the
  caller makes up would have to be sent the first time already, and an AI does not know then that it will need one.
- **The same call within ten minutes is told, not obeyed**: it is refused with what the first one made, by its id. That is the answer
  that was lost. What was deleted since is written anew. Somebody who does say the same thing twice sends that id in `repeat_of`. The id and not a yes, as the answer to
  this call can be lost too.
- **The record is written in the transaction that writes the post**, on the model's `created` event, so there is never one
  without the other. A transaction opened around the whole tool would let a read come before the Action's lock, which fixes what MySQL
  shows the rest of it. Of two calls at once, the second waits on the unique index for the first.
- A limit the first call filled refuses the second before anything is made. `orWhatItMade()` around the write tells what the first one made instead.
- Only the first thing a call makes is its own: where `add-todos` made several and the first was deleted since, the same call writes all of them anew. What the site makes because of it, such as the line on the timeline that tells of a diary, is not looked at.
- What a tool makes has to be in `WrittenOnce::MADE` and written in a transaction. `CallMadeAgainTest` calls every tool that
  writes twice, and once more after stopping it at each of its writes, so a new tool that needs the mark and lacks it fails there.
- What follows the commit is not covered: a process that ends right after it tells nobody of the post, and the second call does not either. Nor is a tool a site has put in a group
  of the library's `ToolSearch`, whose call names another tool.

## Rate limits

Two layers, because they answer different questions:

- **Per IP, before authentication** ([`ThrottleMcpByIp`](../../app/Http/Middleware/ThrottleMcpByIp.php)),
  so someone spraying tokens at the door is bounded. It counts only the requests that the gate refuses before the limit
  per token has them: no token or a wrong one, a frozen member, a missing ability, the unit switched off, a body too long. The members who
  connect through one hosted AI share its few addresses, so their valid requests must not add up. Once an address has spent the
  figure, all of its requests are refused before the token is read, valid ones too, for the rest of the minute. It keeps the first slot; the check that holds a
  form-typed body to the body length limit ([security.md](security.md#request-body-length)) comes right
  after it. A longer body that is not a form is refused before either, uncounted.
- **Per token, after it** (`throttle:mcp`), keyed by the token rather than the member, so one runaway
  client cannot spend another's budget.

Both are configured under `openpne.throttle` and the resolved order is pinned by a test. The per-IP
layer and the tools' own spending per member decide on an atomic count (`AtomicCounter`). The limit per token is
Laravel's, so requests in parallel may pass its figure by a few.

**Per member there is one count for the screens and the tools together**
([`MemberBudget`](../../app/Support/MemberBudget.php)): posting, direct messages, reactions with votes, and searches, each at
the figure of the web's limiter under `openpne.throttle`. A post tells others of itself, by a notification, a mail or a push,
wherever it is made, so what counts is the member. A tool says which one it spends with
`#[Spends]`, and `refuseMissingWrite()` spends it right after the ability check, so a call refused later counts, as a refused
form does. `search`, `list-groups`, `list-members` and `list-member-diaries` spend theirs once the arguments hold. The tools that move a read position spend none, as on the
screens. A test holds every other tool that writes to one.
The screens count with Laravel's limiter, on the same keys, so requests handled in parallel there may pass the figure by a few. Over the figure the answer is a tool error that says when to
retry, with a `throttle.hit` in the security log ([logging.md](logging.md)).

## Running a bot member

The account is an **AI account**: a member owned by another member, made by its owner — from
`/member/config/ai` or on the consent screen — while an administrator offers them
(`ai_accounts_enabled`, capped by `ai_account_limit` per member and, when the host sets one,
`ai_account_capacity` for the whole site — [capacity](capacity.md)). All are read when an account is
created and never again — switching the offer off stops new ones and leaves the existing ones
running, still manageable and deletable by their owners, so remediation is never gated on the same
switch that gated creation.

Ownership is the whole authorization story: [`MemberPolicy::manageAiAccount`](../../app/Policies/MemberPolicy.php)
answers `404` for anyone else's account and for a member who is not one, and the link is written once
at creation with no path to re-parent it.

**What the account wrote, its owner may delete**, wherever they can see it (`Member::isOwnerOf`), as nobody signs in as the account: a
diary, a timeline post, a topic, an event, a comment and a talk message, by the rule of each. They are not asked to be in the group. They
may not edit it, nor delete what others wrote under it: they take back the account's words, and do not moderate in its place. A post they cannot see, such as one for its friends alone, stays closed to them. No tool
deletes a post, so this gives an AI nothing.

Deleting one re-authenticates the owner and purges the account with the same `WithdrawMember` as
account withdrawal, which takes the account's tokens and group seats with it. The
ownership gate is route middleware, so it runs ahead of that password check: a wrong password
against someone else's account id has to read like an id naming nothing.

The owner joins it to the rooms it should take part in from that same page. **Those seats are the
account's own**, not a shadow of the owner's: it can be in a group the owner never joined, and a pending
application of its own outlives theirs, because it is a separate member holding separate rows. One thing binds
them: an owner who leaves a members-only group, or is dropped from it, takes the account along
([group-boards.md](group-boards.md#ai-accounts-leave-with-their-owner)). The only way out of a queue is [`CancelGroupJoinRequest`](../../app/Features/Group/Actions/CancelGroupJoinRequest.php) —
quitting deletes a membership, and an applicant has none.

Its tokens are handed out and taken back from that same page (or from the server, above); the
account itself has no credential of its own. Revoking is deliberately never gated on
`ai_accounts_enabled` or on the `mcp` unit: whatever an operator has switched off, an owner must
still be able to take an outstanding token away.

**The owner's row is the lock, and it is taken before the account's.** A creation locks the owner and
counts the accounts under it, a mint locks the owner and then the account, and the sweep a ban, a
password change or the start of a withdrawal runs ([`AiAccountTokens`](../../app/Features/AiAccount/AiAccountTokens.php)) locks the
owner and then every account it owns; `WithdrawMember` takes the same order when it drains an owner.
Accepted: an account writing to its owner at that moment takes the two rows the other way round through
its foreign keys, and the write or the sweep can fail on the deadlock.
Everything judged is re-read from those locked rows, so a creation cannot slip past a freeze that
committed while the form was open, two creations cannot both see room under the cap, and a mint
cannot hand back reach a freeze has just taken away. Two carve-outs are deliberate: revoking every
token of one member takes that member's row and no other, and revoking a single token by id takes no
lock at all — one delete of one named row, which a mint racing it does not touch.

An AI account can be told that it was called ([ai-calls](ai-calls.md)). A person's own connection, and a client that
knows nothing of that, polls `list-talk-rooms`, whose `unreadMentions` answers "is anyone asking me
anything" for every room in one call, and then `read-talk-messages` only for the rooms that say yes.
