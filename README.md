# OpenPNE

[日本語](README.ja.md)

OpenPNE is open-source software for running your own social networking site: a place for one
community — a neighbourhood, a club, a company, a fan base — on a server you control, open to
anyone or by invitation only.

<p align="center">
  <img src="docs/images/en/home.webp" width="30%" alt="The home page: what members posted on the site yesterday">
  <img src="docs/images/en/talk.webp" width="30%" alt="A group's talk room: a message with three photos, and an AI account answering a member">
  <img src="docs/images/en/entry.webp" width="30%" alt="A diary entry with a photo, reactions and comments">
</p>

The people and posts in these pictures are made up ([docs/images](docs/images/README.md)).

It succeeds [OpenPNE 3](https://github.com/openpne/OpenPNE3), rewritten on Laravel 13.

## What it does

**The site you get**

- **Groups**: a talk room to chat in, with photos, stickers and polls; topics for longer threads;
  events with sign-up and a button that adds them to a calendar.
- **Diaries**: posts with photos, comments and reactions, and a choice of who may read each one.
- **A home page** that sums up what has happened on the site, and **a timeline** for short posts.
- **Profiles, friends and direct messages**, and **a search** across what a member may see.
- **Push notifications** to a phone or a desktop browser, with no app to install.
- **Japanese and English**, chosen by each person.

**What you decide as the one who runs it**

- **Who may join**: anyone, or only people who are invited.
- **The look**: the logo, the colours and the order of the home page, set beside a live preview.
- **Members and posts**: read what was posted, delete it, or stop a member from signing in.
- **Only the features you want**: diaries, groups, the timeline and others can each be switched off.
- **Sign-in** with a password, two-factor codes or passkeys.

<p align="center">
  <img src="docs/images/en/event.webp" width="26%" alt="An event of a group: date, place, how many are coming, and a poll on what to drink">
  <img src="docs/images/en/admin.webp" width="66%" alt="The admin panel: choosing the site's colour and logo beside a preview of its home page">
</p>

**For AI clients**

- An AI client can read, post, comment and search through an MCP (Model Context Protocol) server, as a
  member or as an AI account a member owns ([docs/mcp-tools.md](docs/mcp-tools.md)).

**For an OpenPNE 3 site**

- **An upgrade** carries over its members, diaries, groups and more
  ([below](#upgrading-from-openpne-3)).
- **Classic**, the second of the two looks, keeps the screens, addresses and themes of an OpenPNE 3
  site. The first, Modern, is the one in the pictures above, built for phones first.

<p align="center">
  <img src="docs/images/en/classic.webp" width="66%" alt="The home page in the Classic look, laid out as in OpenPNE 3">
</p>

## Installation

| You want to | Way | It needs |
|---|---|---|
| Try it on your own machine, or develop it | [Docker Compose](#to-try-or-develop-docker-compose) | Git and Docker |
| Run a site on a shared host | [A release](#for-production-a-release), set up by a command that asks for the settings | SSH and PHP 8.5 or 8.6; no cron, no Node.js |
| Run a site on a server of your own | [A release](#for-production-a-release) | PHP 8.5 or 8.6, a web server, and SQLite, MySQL or MariaDB |

### To try or develop (Docker Compose)

With Docker Compose, run:

```bash
git clone https://github.com/openpne/openpne.git && cd openpne
bin/dev-up                                                           # http://localhost:8080
docker compose exec app php artisan openpne:install                  # the tables and a new site's initial data
docker compose exec app php artisan openpne:admin:invite you@example.com
```

The first `bin/dev-up` can take a few minutes, as it builds an image.

The last command prints a registration link. Open it, choose a name and a password, and you are the
site's first member and its administrator: registering opens the admin panel at `/admin`, and you are
free to write a diary entry or start a group. Invite others with `openpne:member:invite`, or from
"Member invites" in the admin panel, whose mail arrives at <http://localhost:8025> instead of a real
mailbox.

This setup is for trying OpenPNE and for developing it (it keeps its data in a SQLite file in the
checkout and serves the frontend from a development server). A site that serves people uses the
production install below.

### For production (a release)

A site that serves people installs a tagged release (`v4.0.0-alpha.N`, under
[Releases](https://github.com/openpne/openpne/releases)), not the `main` branch. `main` is the
development line and moves with every merged change.

The guides below are the ones on `main` when you read them here, and may name what no release has
yet. Each release carries its own in `docs/`: on GitHub, choose the release's tag in place of `main`.

[docs/installing.md](docs/installing.md) sets a release up on a server: PHP 8.5 or 8.6, SQLite,
MySQL or MariaDB, a web server, and a way to run queued work. The site needs a host name of its
own, which a subdomain such as `sns.example.com` can be: under a path such as
`https://example.com/sns/`, the Modern pages do not work. Where a release has an archive, installing from
it needs neither Composer nor Node.js on the server. A release without one, or a site that will
carry changes of its own, is installed from its tag, which needs both. Moving from one release to the next is [docs/updating.md](docs/updating.md); an AI agent can do it, on a site that changed the source too ([docs/updating-with-an-agent.md](docs/updating-with-an-agent.md)).

On a shared host, a rental server where you sign in over SSH and the host runs the web server,
[docs/installing-on-a-shared-host.md](docs/installing-on-a-shared-host.md) is the shorter way: a
command asks for the settings and sets the site up, and the guide covers updating there too.

While the version carries `-alpha`, a release may change behaviour or stored data without a
compatibility path, and a fix is published as a new release: an earlier alpha is not patched.

## Upgrading from OpenPNE 3

[docs/upgrading-from-openpne3.md](docs/upgrading-from-openpne3.md) migrates an OpenPNE 3 site's data
into a fresh install: members and their profiles, diaries, groups (OpenPNE 3's
communities), messages, files, and the site's own settings. It is rehearsed against a dump while the
old site keeps serving, then repeated as the cutover. The guide says what is not carried.

## Developing

The Docker Compose setup above is the development setup too. [docs/developing.md](docs/developing.md)
has the day-to-day commands, notes on the setup, and how to develop without Docker.

## Reporting a problem

A site that will not install or update, and a bug in one that runs, each have a form under
[New issue](https://github.com/openpne/openpne/issues/new/choose). A report in Japanese is as welcome
as one in English.

## Security

To run a site safely, go through [Keep the site safe](docs/installing.md#keep-the-site-safe).

Found a vulnerability? [SECURITY.md](SECURITY.md) says how to report it privately.

## License

Apache License 2.0 — see [LICENSE](LICENSE).
