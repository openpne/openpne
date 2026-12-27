# Tools placed in a group

A member has the AI they use make a small program, one HTML page such as a duty roster, and places it in a group. Everyone in
the group opens it and works on the same records. The screens call it a mini app (ミニアプリ), and the code a tool. Modern only. The site gives no AI anything: the member copies a request
([`resources/tool-brief`](../../resources/tool-brief)) to their AI and pastes its answer back.

The person who placed a tool is taken to be hostile, and so is what their AI wrote after reading somebody else's text.

## The two frames

There is no second domain on most sites, so the wall is the browser's sandbox and not an origin.

1. **The site's page** (`tool-frame.tsx`) holds the tool as text. It never becomes a page at an address of the site: no route
   answers with it as HTML. The page speaks to the outer frame alone and serves four things: list, add, change and remove a
   record of *this* tool. It checks every message as if the frame's own script were not there.
2. **The outer frame** (`/tool-frame`) is the same bytes for everybody: no session, no cookie, no tool. Its origin is nobody's,
   by the `sandbox` in the element and again in the header, and it does nothing where that is missing. Its policy
   (`ToolFrameController::POLICY`) stands in the header and in the page, for a server that drops one.
3. **The inner frame** is a `srcdoc` with the tool. It inherits the policy, so it loads nothing and connects nowhere; and as
   the *outer* frame's `frame-src 'none'` governs where the inner one goes, it cannot leave by a link, a form or
   `location` with what it knows in the address. With one frame, that rule would have to be on the whole Modern page.

A tool never runs in a list or on the group's page. In Firefox and Safari a tool that never stops takes the page it is on with
it, so it is changed and deleted from the list, and the form does not run it as it stands.

**Opening writes nothing.** The outer frame passes a write on only once somebody has pressed something in it
(`navigator.userActivation` of a window the tool cannot reach). After that a tool can write what it likes in that member's name,
in its own records only. So `by` says in whose browser it was written, not what they meant.

## What a tool is told

The names and ids of the group's members, who is looking, and its own records. All of it the author can read as a member of the
group, which is why no tool is open to people outside the group, also where the group's boards are.

## What is left

- WebRTC and bare connections (`preconnect`) are covered by no policy. The frames take away what would start them, which hinders
  and does not prevent. A tool could tell a server of its author's that somebody opened it, and from which address; what else it
  could tell, the author can read anyway, until they leave the group.
- A tool can draw a false login form inside its own frame. The line above the frame, which the tool cannot cover, says who
  placed it and not to enter a password.

## Whose it is

- Who may place one is the group's choice (`ToolPlacement`): every member, those who manage it, or nobody, which also puts away the
  ones placed. The site's switch `groupTools` is off until an administrator turns it on.
- Whoever placed it, and those who manage the group, change and delete it. The last text is kept, to go back to.
- A tool is the group's: when its author leaves or withdraws it stays with its records, without their name. Deleted, it takes
  its records along. A record's text is the tool's, and may hold names a withdrawn member typed.
- An AI account uses tools as any member and places none: what it reads can hold orders, and a tool runs in everybody's browser.

## Records

One row each, JSON as text, at most 8 KB; 1000 records and 1 MB for a tool. A change names the version it saw and is refused
when somebody was first. An open page asks every 15 seconds, and on coming back to it, whether `records_version` has moved.
