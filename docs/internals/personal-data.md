# Personal data

What a site holds about its members, how each kind is protected, and when it goes. Whoever runs the
site answers to its members for this; the page is what they need from the software to do so.

## Kinds

**Secrets** let someone act as the member. **Private** data is seen by the member, by those they
addressed it to, and by nobody else on the site's pages. **Shared** data is seen by the audience the member
chose for it.

| Kind | Data | Protection |
|---|---|---|
| Secrets | Password; authenticator secret and recovery codes; password reset code and the page an operator prints for a member; tokens of mailed links, AI accounts and AI clients; address and key of the program told when an AI account is called; refresh token of an identity provider, where the site asks after accounts stopped there | Hashed, or encrypted where the value is needed again ([keys.md](keys.md)). Shown to the member as it is made, never to an administrator. Not logged, except that `MAIL_MAILER=log`, for a site without mail yet, writes the mails and their links to the application log |
| Private | Email address, login ID | Shown to the member and to administrators; the login ID, or the address without one, also to the friends the member chose as [helpers](security.md#a-helper). In the security log only for the events about an address ([logging.md](logging.md#pii--injection-contract)); in the application log where a mail server refused one |
| Private | Accounts at identity providers that sign the member in: the provider, a digest of the account, its address or name there, when it was connected and last used, and where the site asks after it, when it was last asked and found stopped | Shown to the member alone, on their settings, except the last two, which nobody is shown. They go when the member disconnects one or the password changes |
| Private | Direct messages | Read by the two sides. The admin panel does not show their text; a picture or file sent in one is in its list of stored files |
| Private | IP addresses and browsers: the device list, new-browser notices, the security log | The device list is shown to the member alone; the log is on the server |
| Private | Who called an AI account, when, where and whether by writing, reacting or voting; in a poll without names not who | The last calls are shown to its owner |
| Private | What an AI account proposed to the administrators, with the words it quotes from posts | Shown to administrators, and to the account that proposed it. The words go once it is answered |
| Private | Names of people without an account whom an organizer signed up for an event | Shown to those who may edit the event; others see how many ([group-boards.md](group-boards.md)). They go when the organizer takes them off, or with the event |
| Private | Who may help whom with a forgotten password, and the browser that asked for it | Shown to the two; the browser to the member alone |
| Private | The entries of a member's own calendar | Shown to the member alone, on the site and to an AI client they connected ([group-calendar.md](group-calendar.md#a-members-own)) |
| Private | A member's own to-dos | Shown to the member alone ([group-todo.md](group-todo.md#a-members-own)) |
| Private | Who blocked whom, notification settings, drafts | Shown to the member alone |
| Shared | Name, pictures, profile, diaries, timeline posts, comments, group posts, entries of a group's calendar, a group's to-dos with who is in charge and who did them, reactions | By the audience of each ([diary.md](diary.md), [timeline.md](timeline.md), [member-profile.md](member-profile.md), [group-boards.md](group-boards.md)). Administrators can read diaries, comments and group posts of any audience, and stored files, to moderate |

Beyond the encrypted secrets, the database stores all of this as it is: whoever can read the database, or a
backup of it, can read it, direct messages included. The site has no protection against its own server's
administrator.

A member page is sent with `Cache-Control: no-cache, private`, so a shared cache does not keep it, and a
page that shows a secret with `no-store`.

## How long it stays

| Data | Until |
|---|---|
| What a member wrote or set | They delete it, or they withdraw |
| Mailed links | The daily cleanup after they expire: a day for registration, an hour for an address change or a password reset, seven days for taking back a second factor. An invitation to be an administrator goes seven days after it has expired |
| A page an operator printed for a new password | It is used, the password changes, or the daily cleanup after 24 hours |
| Password reset code | It is used or replaced, or the password changes otherwise ([security.md](security.md#a-forgotten-password-without-mail)). After a change by a helper's word it stays, and stops working seven days later |
| Requests for a helper's word | Ten days |
| Sessions | 30 days unused, 400 days at most ([sessions.md](sessions.md#lifetimes)) |
| Known browsers | 400 days unused |
| Notifications | 90 days once read, 180 days unread |
| Calls of AI accounts | 30 days |
| Proposals of AI accounts | A year, or seven days when nobody answers; words quoted from a post until the answer, also of a post deleted meanwhile |
| Operations of administrators | A year. Members are named by id |
| Security log | The newest `LOG_SECURITY_DAYS` files, 90. A file is one day on which something was logged, so a quiet site keeps longer |
| Application log | The newest `LOG_DAILY_DAYS` files, 14, in the same way |
| A mail or push that could not be sent, with the address and what it says | Until the host clears it: `php artisan queue:flush` (table `failed_jobs`) |
| Backups, the web server's log | As the host decides |

The daily cleanup runs without cron as well ([runtime.md](runtime.md#scheduled-tasks)).

## When a member withdraws

`WithdrawMember` deletes the account with its profile, pictures, settings, diaries, timeline posts,
own calendar and to-dos, sessions, tokens and AI accounts. What others are part of stays without the author's name: direct messages,
comments on other members' diaries, and topics, events, comments, to-dos and messages in groups. A group with no other
member is deleted. The logs and backups made before keep what they hold for the times above.

## What leaves the site

- **Mail**, to the member's own address, with the text of the post it is about where the template has it.
  The operator's address is told of a withdrawal, with the name and address of who left. A site with
  `OPENPNE_MAIL_ENABLED=false` sends none, and tells its administrators on the site, by name.
- **Push notifications**, through the push service of the member's browser. The service sees when one is sent, not
  what it says ([notifications.md](notifications.md)).
- **Link previews**: the site fetches a linked page itself, so the page's server sees the site's address, not
  a member's ([link-cards.md](link-cards.md)).
- **An AI client** a member connected reads what that member can read, within what they allowed ([mcp.md](mcp.md)).
- **A program that is told when an AI account is called** gets ids and the kind of place, no name and no text
  ([ai-calls.md](ai-calls.md)).
- **A YouTube link** in a post has the reader's browser load the video's picture from YouTube with the page, and
  the player once it is pressed. YouTube sees the reader's IP address ([link-cards.md](link-cards.md#youtube-videos)).
