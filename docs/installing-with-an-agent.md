# Installing with an AI agent

Instructions for an agent asked to install OpenPNE. They say what to find out before the install and
how to end it; the steps are in the guides this links to. All belong to the release this file came
in: read them from the same place as this file, and install that release.

To hand the job over, a person gives the agent this, in any language:

```text
Read https://www.openpne.jp/agents.md and install OpenPNE on my server.
```

Talk to the person in their language. An agent that cannot run commands on the server gives them the
commands a step at a time, and asks what each printed.

## 1. Choose the guide

| The server | The guide |
| --- | --- |
| One the person administers, with `sudo` | [installing.md](installing.md) |
| A shared host without it | [installing-on-a-shared-host.md](installing-on-a-shared-host.md) |

Read the guide to its end before you start. A site moved from OpenPNE 3 follows
[upgrading-from-openpne3.md](upgrading-from-openpne3.md) instead, which installs an earlier release first, and holds members' data from the
start, so the choice in the next section comes first.

## 2. Look at the server

You may be running somewhere else than on the server, such as on the person's own computer. Do not
install there in its place. If you were not told how you can reach the server, ask for it together
with the questions in the next section.

Change nothing yet. Find out whether the server has what the guide asks for, and whether it holds
another site or other people's data. Do not open such files: their names are enough.

What an agent reads goes to the company that runs its model, unless that is the person's own machine,
and one that runs commands on a server can read what is there. Where there is such data, tell the
person so before you go on, and let them choose: you work on the server, or
[you explain and they type](ai-help-steps.md#installing). We recommend the second, but it is theirs to decide.

## 3. Ask once

Ask everything in one message, and say what only the person can do: DNS, the certificate, the
host's control panel. **Do not start before you have the first two answers**: an address made up for
the time being has to be replaced in several places later.

| Ask for | Without an answer |
| --- | --- |
| The site's host name, for the site alone; not a path such as `/sns/` | Wait |
| The first administrator's email address | Wait |
| The site's name | `OpenPNE` |
| The database | SQLite |
| The time zone | The person's own, such as `Asia/Tokyo` |
| The SMTP server that sends the site's mail | Leave mail for later |

Passwords do not go into the conversation: the person types them, into `.env` or where
`openpne:setup` asks. Setup needs a terminal; without one, the person runs it.

## 4. Install

Follow the guide.

- Do not print passwords, keys or `.env`.
- Do not delete or overwrite a site, a database or a setting that was there before without asking.
- Do not register as the administrator, nor open the registration link. That is the person's.
- Do not pass on the registration link the guide or setup prints. The block below makes a new one,
  which ends it, after the keys have changed.

## 5. End it

1. The site opens over HTTPS, and `php artisan openpne:check` finds nothing missing. Pass on its
   warnings that need something done.
2. A backup runs every day from cron, and has run once. Where there is no cron, give the person the
   command.
3. Tell the person, briefly:
   - the site's address, and what is left to do, such as mail;
   - how to take your access away, and which passwords you saw, to be changed;
   - **one block to paste after that**, with this server's paths and users in it. It makes the site's
     keys again and restarts what holds the old ones, as
     [Installing](ai-help-steps.md#installing) says, then prints the registration link
     with `php artisan openpne:admin:invite <email>`. Setup writes `OPENPNE_VAPID_` keys into `.env`:
     where they are there, the block replaces them too. Say why it is best done before anyone is
     invited, and leave it to them.
