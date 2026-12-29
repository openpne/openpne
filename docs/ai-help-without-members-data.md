# Getting help from an AI without showing it members' data

[日本語](ai-help-without-members-data.ja.md)

An AI can help install, set up, update and change an OpenPNE site without reading what members write or who they are. This
page says how, and what each way still shows it. The report and the connection to the settings came after 4.0.0-alpha.5: an earlier release has neither.

What an AI reads goes to the company that runs it, unless its model runs on a machine of your own. An AI that can run commands on the server can read the site's database, whatever
it was told, so telling it not to look is not enough. **Keep it off the server that holds members' data**, and hand it one of these instead:

| To get help with | Give the AI |
| --- | --- |
| [Installing](#installing) | The new server, before anyone joins |
| [An error, or a server setting](#an-error-or-a-server-setting) | The report the site makes for this |
| [The settings of the admin panel](#the-settings-of-the-admin-panel) | A connection that reaches the settings alone |
| [Updating, or changing the source](#updating-or-changing-the-source) | The source, and a trial site with no members |

## What not to hand over

- The database, and any backup or dump of it
- `.env`, which holds the keys and passwords
- `storage/`: uploaded pictures, keys, and logs, whose errors can quote a post
- A login to the server, the database or the admin panel, or a browser signed in to them
- A picture of a screen that shows members, posts or mail addresses

## Installing

A site nobody has joined holds no members' data, so an AI may do the whole of [installing.md](installing.md) or
[installing-on-a-shared-host.md](installing-on-a-shared-host.md) on the server. A site moved from OpenPNE 3 has
members from the start: do not let an AI onto the server it is moved on.

If the server holds another site, or anything else that is private, the AI can reach that too. Then let it explain the steps
and type them yourself.

**Before you invite anyone**, take its access away:

1. Remove its SSH key from `~/.ssh/authorized_keys`, and stop the program if it runs on the server. This takes a key of its own: do not lend it yours.
2. Change every password it saw: the server's, the database's, the mail server's, and your own on the site. The new ones go in `.env` too, and
   the database's also in `openpne-data/mysql-backup.cnf` where there is one, or the backup fails.
3. End what connects it to the site: *Settings → Connected apps*, and the access tokens on the page of an AI account.
   `php artisan openpne:mcp:token --revoke --id=<member id>` deletes the tokens made on the server.
4. Make the site's own keys again, as the user the site runs as, since the old ones can forge what the site signs. Run them in the site's directory, where `artisan` is:

   ```bash
   php artisan key:generate --force
   php artisan passport:keys --force
   php artisan optimize        # only if you have run it before
   ```

   The first says `Application key set successfully`. Where it says `Unable to set application key` instead, the key has not changed:
   in `.env`, write the line as `APP_KEY=` and the value alone, without quotes, spaces or `export`, and run it again. 4.0.0-alpha.6
   and the releases before it need this on a site made with `openpne:setup`, which writes the quotes.

   Do this while the site is empty. Later it makes what the site has encrypted unreadable, such as two-factor
   authentication, so set up your own again if you already had. Where `.env` has `OPENPNE_LIVE_SECRET` or the `OPENPNE_VAPID_` keys, make those again
   as [Live updates](installing.md#live-updates-optional) and [Push notifications](installing.md#8-push-notifications-optional) say.
5. Restart what keeps running with the old settings, where you set it up: `sudo systemctl restart openpne-worker`, and
   `openpne-live` the same way.

## An error, or a server setting

On the server, as the user the site runs as, in the site's directory:

```bash
php artisan openpne:report
```

Paste what it prints to the AI. On a site that does not start, it says what stops it. Otherwise it holds the versions, the kind of database, queue and mail, the settings that differ from the
standard, the results of the site's check, and the errors of the last seven days by their kind and place in the code. It leaves out what
members wrote, who they are, addresses, account names, passwords, keys and the messages of errors. **Read it through before you
paste it**, all the same. *Site administration → Report for an AI* in the admin panel shows a shorter one, for when you cannot run commands.

Do not paste the output of `openpne:check` or a log in its place. The check names the site's address, its directories and with them
the account on the server, a log can quote a post, and other commands can print the value of a broken line of `.env`.

Where the AI answers with a command, ask what it prints before you paste that back.

## The settings of the admin panel

An AI can read the settings and propose changes, and you approve each one in the admin panel. It is never shown a post, a message
or a member, and it changes nothing by itself. This takes an AI that can connect to an MCP server, and, where it runs on a service of its maker's, a site
open to the internet over HTTPS.

1. In your own settings on the site, open **AI accounts** and make one for this. A new site does not offer them: first switch on **Allow members to
   create AI accounts** in the admin panel (*Settings → AI account settings*). You may switch it off again once yours is made.
2. Connect the AI: **Connect your AI** in your settings shows the address to give it. Where that is missing, *Settings → Feature settings* has **MCP server** switched off, or the site lacks the keys
   [Let AI apps sign in](installing.md#let-ai-apps-sign-in) speaks of. On the screen that asks for your consent,
   choose the AI account, not yourself, and tick **Site settings only**.
3. In the admin panel, find the AI account in the **Member list** and choose **Let it propose changes of the settings** from its menu.
4. Tell the AI what you want the site to be like. What it proposes waits in the admin panel under **Proposals by AI**, each with the value now and
   the one proposed: **Approve** changes the setting, **Decline** leaves it. One nobody answers lapses after 7 days.
5. When you are done, choose **Stop it proposing changes of the settings** from the same menu of the member list, and **Disconnect** the AI under *Settings →
   Connected apps*.

For an AI that takes an access token instead of signing in, the page of the AI account makes one with the same choice, and so does
`php artisan openpne:mcp:token --settings-only --id=<member id of the AI account>` on the server.

What it still sees is what administrators wrote into the settings, such as the site's name, the terms and notices. The limit is the
connection's, not the account's: another connection of the same AI account, made without the choice, reads posts as a member does. Keep this
account for the settings.

## Updating, or changing the source

The source holds nothing of the members. Let the AI work on it on another computer, and put the result on the server yourself.

- **The source is unchanged**: nothing needs an AI on the server. Follow [updating.md](updating.md), or the part on updating in
  [installing-on-a-shared-host.md](installing-on-a-shared-host.md#updating), and use [the report](#an-error-or-a-server-setting) if a step fails.
- **The source was changed**: hand the AI [updating-with-an-agent.md](updating-with-an-agent.md) with a copy of the site's source. Step 3 there
  packs one without `.env`, `storage/` and the database: run those commands yourself, and look at the list before you hand the file over. The AI does the
  steps up to the archive to install, and tries it on an empty site. You do step 6, which is on the server.
- **A new feature or a changed screen**: the same, with [changing-the-source.md](changing-the-source.md). `bin/dev-up` starts an empty site to
  try it on, and members and posts can be made up there. Never copy the real database to it.

## A text to give the AI

> Help me with my OpenPNE site without seeing its members' data. Do not ask for access to the server or the database, for `.env`, a log, a
> backup, or a picture of a screen with members on it. When you need to know the state of the site, ask me for the output of
> `php artisan openpne:report`. Give me the commands to run one at a time, say what each does and whether its output can hold members' data, and
> wait for my answer. The guides are in `docs/` of https://github.com/openpne/openpne, at the tag of the release I run.
