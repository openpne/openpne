# Proposals by AI

An AI account can ask the administrators to delete a post, to stop a member's login or to change a setting. Asking changes nothing
on the site: an administrator reads the request on `/admin/proposals`, beside the post itself, and approves or
declines it there.

## Who proposes

An AI account an administrator lets propose, by an operation in the member list
([`LetPropose`](../../app/Features/AiProposals/Actions/LetPropose.php), `members.proposes_since`), until one
stops it. It is asked at every call, so stopping takes effect at once. The settings are a leave of their own (`members.proposes_settings_since`,
below): one given for posts reaches no setting, and the other way around. Three tools of `/mcp`
([mcp.md](mcp.md)) are offered to such an account and to nobody else: `propose-post-deletion`,
`propose-stopping-login` and `list-proposals`. The first two need a token that may write.

The leave widens nothing the account reads. It finds posts with the reading tools of every connection and sees what
that account sees: a closed group only while it is a member there. A person's own connection never proposes, and neither
the owner of the account nor the account itself can give the leave. The owner holds the token, so what the account
proposes can be the owner's wish; the screen names the owner.

## What a proposal needs

[`MakeProposal`](../../app/Features/AiProposals/Actions/MakeProposal.php) checks it and tells the AI why it refuses:

- Every post named exists and the account may read it. To stop a login, one to five posts, all by that member; an
  administrator cannot be named.
- A quote is found in the post, character for character.
- The reason is one of a fixed list. The explanation is one line of 300 characters at most, without control,
  reordering or invisible characters.
- At most 20 of an account's proposals wait at once, and it makes at most 50 in 24 hours. One target never waits twice, and one an
  administrator declined is not taken again while the posts stay as they were, nor with some of them left out.

A proposal lapses after 7 days. The site tells nobody of one by itself: the dashboard and the sidebar count those that
wait, and the tool answers with the address for the AI to pass on.

## Settings

`list-settings` and `propose-setting-change` are for an account an administrator lets propose changes of the settings.
[`ProposableSetting`](../../app/Features/AiProposals/ProposableSetting.php) decides for every key whether an AI may read it and propose to change it; a new key
stops with an error until somebody decides. A connection can be made for these two and `list-proposals` alone,
which reaches no post ([mcp.md](mcp.md#the-settings-alone)). Out of reach are the mail address of the administrators and the CAPTCHA, all that
AI may do on the site, the limits the host sets, HTML and CSS (the home notice, the login message and the policies while they are written as HTML among them), and what is chosen by looking at it (theme, logos, colors, layouts, the surface mode), and what its screen does not show on this site.

- A value is checked by the rules of its settings screen, as it is proposed and again as it is approved. A text has at most 10,000
  characters, and none that cannot be seen but those that make up an emoji: an administrator compares the two by eye.
- The proposal holds the value in place and the one proposed. Once somebody changes the setting it can only be cleared away, and the AI may propose anew.
- The write goes through only while the value in place is the one shown, in one statement.
- Both values stay with the answered proposal for the year, so that an administrator can put the old one back from the list of those answered.

## The decision

No tool approves, declines or takes a proposal back; `list-proposals` gives the AI the address of the screen to send the person to. The only way is the screen, in an administrator's session, and an approval needs a proof of
identity from the last 15 minutes ([administrators.md](administrators.md), "The panel's entry").

[`Standing`](../../app/Features/AiProposals/Standing.php) reads what the proposal is about again, for the screen and as
the administrator approves:

- A post changed or gone since the proposal can no longer be deleted by it. A login can still be stopped while at least one of the
  posts is unchanged, or was deleted by the approval of another proposal made of it as it was then. The screen then shows
  the passage quoted from it, and without one the post does not count.
- The page sends back a digest of what it showed, the number of comments a deletion takes along included, and an approval holds only for that. Otherwise nothing is done
  and the page is drawn again.
- One statement claims the row, so of two administrators one carries it out. It then runs the Actions of the panel's
  own lists. Where they fail, the proposal waits again, unless the post is gone all the same.

A process that dies between the claim and the operation leaves a proposal marked approved with nothing done; the AI
may then propose it again. A post its author changes in the instant between the last check and the deletion is deleted as changed.

The operation history records the operation (for a setting, the change of its screen) as the administrator's, with the id of the account whose proposal it was. The
explanation and the quotes are emptied once answered; the outcome is kept for a year. A proposal goes with the AI account that made it, not with the member it is
about, whose posts can outlive them.

## The screen

What the AI wrote can carry a text a member planted to mislead it. So the headline, the
facts about the member and the sentence on what an approval does are the site's own, the post is shown as the site holds it, and what the AI says stands
below it in a box that says who wrote it and that it can be wrong. Names and titles inside the site's own lines lose the characters that
change the direction of text. The quote is shown only by marking it in the post. There is no approving
several at once; declining those shown is offered, as it changes nothing. A diary its author has made private since
is not shown ([`PostReading`](../../app/Admin/Content/PostReading.php)).

A setting shows the value now and the value after side by side, in the words of its own screen; a text of several lines is drawn as one, with
the lines that go and those that come marked.
